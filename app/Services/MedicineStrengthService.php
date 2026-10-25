<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Satuan;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MedicineStrengthService
{
    public const MEASUREMENT_UNIT = 'MG';

    public const DENOMINATORS = ['TABLET', 'KAPLET', 'KAPSUL'];

    public const SUPPORTED_BASE_UNITS = self::DENOMINATORS;

    public const FIELDS = ['strength_value', 'strength_unit', 'strength_denominator_unit', 'dose_calculation_enabled'];

    public function baseCode(Item $item): ?string
    {
        // Always query the actual mappings; never rely on legacy satuan or a stale relation.
        $bases = $item->itemUnits()->where('factor_to_base', 1)->with('satuan')->get();

        return $bases->count() === 1 ? $this->code($bases->first()->satuan?->kode) : null;
    }

    public function supportsBaseCode(?string $baseCode): bool
    {
        return in_array($this->code($baseCode), self::SUPPORTED_BASE_UNITS, true);
    }

    public function clearIfUnsupportedBase(Item $item): void
    {
        if ($item->tipe_item === 'obat' && $this->supportsBaseCode($this->baseCode($item))) {
            return;
        }

        if ($item->strength_value === null && $item->strength_unit === null
            && $item->strength_denominator_unit === null && ! $item->dose_calculation_enabled) {
            return;
        }

        $item->forceFill([
            'strength_value' => null,
            'strength_unit' => null,
            'strength_denominator_unit' => null,
            'dose_calculation_enabled' => false,
        ])->save();
    }

    public function validate(Item $item): array
    {
        $raw = $item->getAttributes();
        $value = $raw['strength_value'] ?? null;
        // SQLite may return DECIMAL as float; the decimal cast restores the stored
        // six-place contract. New inputs still must be exact decimal strings/integers.
        if (is_float($value) && $item->exists && ! $item->isDirty('strength_value')) {
            $value = $item->strength_value;
        }
        $value = is_string($value) ? trim($value) : $value;
        $value = $value === '' ? null : $value;
        $unit = $this->code($raw['strength_unit'] ?? null);
        $denominator = $this->code($raw['strength_denominator_unit'] ?? null);
        $enabled = $raw['dose_calculation_enabled'] ?? false;
        Validator::make(['dose_calculation_enabled' => $enabled], ['dose_calculation_enabled' => 'required|boolean'])->validate();
        $enabled = (bool) $enabled;
        $present = count(array_filter([$value, $unit, $denominator], fn ($v) => $v !== null));
        if ($present !== 0 && $present !== 3) {
            $this->fail('strength_value', 'Lengkapi nilai, satuan, dan satuan fisik kekuatan obat.');
        }
        if ($present === 3) {
            if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^\d{1,6}(?:\.\d{1,6})?$/D', (string) $value)
                || BigDecimal::of((string) $value)->isLessThanOrEqualTo(0)) {
                $this->fail('strength_value', 'Nilai kekuatan harus positif, maksimal 999999.999999 dan 6 angka desimal.');
            }
            if ($unit !== self::MEASUREMENT_UNIT) {
                $this->fail('strength_unit', 'Satuan kekuatan yang didukung hanya MG.');
            }
            if (! in_array($denominator, self::DENOMINATORS, true)) {
                $this->fail('strength_denominator_unit', 'Satuan fisik harus TABLET, KAPLET, atau KAPSUL.');
            }
            if ($item->tipe_item !== 'obat') {
                $this->fail('tipe_item', 'Kekuatan terstruktur hanya untuk item obat.');
            }
            if ($this->baseCode($item) !== $denominator) {
                $this->fail('strength_denominator_unit', 'Satuan fisik kekuatan harus sesuai satu satuan dasar faktor 1.');
            }
            $value = (string) BigDecimal::of((string) $value)->toScale(6);
        }
        if ($enabled && ($present !== 3 || $item->tipe_item !== 'obat' || ! $item->is_active)) {
            $this->fail('dose_calculation_enabled', 'Bahan racikan terstruktur harus berupa obat aktif dengan kekuatan lengkap dan valid.');
        }

        return ['strength_value' => $value, 'strength_unit' => $unit, 'strength_denominator_unit' => $denominator, 'dose_calculation_enabled' => $enabled];
    }

    /** Admin input never supplies the authoritative physical denominator. */
    public function saveAdminInput(Item $item, array $input, ?string $targetBaseCode = null, ?string $targetType = null): void
    {
        $targetBaseCode ??= $this->baseCode($item);
        $targetType ??= $item->tipe_item;

        // Unsupported units cannot carry strength or structured-dose capability.
        // Normalize crafted/disabled form payloads away before the unit mapping changes.
        if ($targetType !== 'obat' || ! $this->supportsBaseCode($targetBaseCode)) {
            $item->forceFill([
                'strength_value' => null,
                'strength_unit' => null,
                'strength_denominator_unit' => null,
                'dose_calculation_enabled' => false,
            ])->save();

            return;
        }

        if ($input === []) {
            return;
        }

        $value = $input['strength_value'] ?? null;
        $unit = $input['strength_unit'] ?? null;
        $hasValue = $value !== null && $value !== '';
        $hasUnit = $unit !== null && $unit !== '';
        $item->fill([
            'strength_value' => $value,
            'strength_unit' => $unit,
            'strength_denominator_unit' => $hasValue || $hasUnit ? $this->baseCode($item) : null,
            'dose_calculation_enabled' => $input['dose_calculation_enabled'] ?? false,
        ]);
        $item->forceFill($this->validate($item))->save();
    }

    public function eligible(Item $item): bool
    {
        try {
            return $this->validate($item)['dose_calculation_enabled'];
        } catch (ValidationException) {
            return false;
        }
    }

    public function format(Item $item): ?string
    {
        try {
            $data = $this->validate($item);
        } catch (ValidationException) {
            return null;
        }
        if ($data['strength_value'] === null) {
            return null;
        }
        $value = \App\View\RacikanPresentation::number($data['strength_value']);

        return $value.' mg/'.$data['strength_denominator_unit'];
    }

    /** Prevent a unit write/delete from invalidating stored strength, even if disabled. */
    public function guardUnitMutation(ItemUnit $unit, bool $deleting = false): void
    {
        $item = Item::find($unit->id_item);
        if (! $item || $item->strength_value === null) {
            return;
        }
        $bases = $item->itemUnits()->where('factor_to_base', 1)
            ->when($unit->exists, fn ($q) => $q->where('id', '!=', $unit->id))->with('satuan')->get()
            ->map(fn ($u) => $this->code($u->satuan?->kode));
        if (! $deleting && (int) $unit->factor_to_base === 1) {
            $bases->push($this->code(Satuan::find($unit->satuan_id)?->kode));
        }
        if ($bases->count() !== 1 || $bases->first() !== $item->strength_denominator_unit) {
            $this->fail('strength_denominator_unit', 'Perubahan satuan dasar tidak sesuai kekuatan obat. Hapus konfigurasi kekuatan terlebih dahulu.');
        }
    }

    private function code(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            $this->fail('strength_unit', 'Kode satuan tidak valid.');
        }
        $value = strtoupper(trim($value));

        return $value === '' ? null : $value;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
