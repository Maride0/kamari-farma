<?php

namespace App\View;

use App\Models\Rme;
use Brick\Math\BigDecimal;

/** Pure read-only presentation of eagerly loaded clinical snapshots; never consults Item/POS. */
class RmePrescriptionSnapshot
{
    public static function forRecord(Rme $history): ?array
    {
        $prescription = $history->relationLoaded('eResep') ? $history->getRelation('eResep') : null;
        if ($history->status_rme !== Rme::STATUS_FINAL || ! $prescription
            || $prescription->status_eresep !== 'final'
            || $prescription->id_rme !== $history->id_rme
            || ($prescription->id_pasien !== null && $prescription->id_pasien !== $history->id_pasien)) {
            return null;
        }
        $items = $prescription->relationLoaded('items') ? $prescription->getRelation('items') : collect();
        $racikans = $prescription->relationLoaded('racikans') ? $prescription->getRelation('racikans') : collect();

        return [
            'id' => self::text($prescription->id_eresep),
            'notes' => trim((string) $prescription->catatan),
            'items' => $items->map(fn ($item) => [
                'id' => $item->id, 'name' => self::text($item->nama_item_snapshot),
                'quantity' => self::decimal($item->getRawOriginal('qty')), 'unit' => self::text($item->satuan_snapshot),
                'dose' => PrescriptionDose::format($item->dosis, $item->satuan_snapshot),
                'usage' => self::text($item->aturan_pakai, '-'), 'notes' => trim((string) $item->catatan_item),
            ])->all(),
            'racikans' => $racikans->map(function ($group) {
                $ingredients = $group->relationLoaded('ingredients') ? $group->getRelation('ingredients') : collect();

                return [
                    'id' => $group->id_racikan, 'name' => self::text($group->nama_racikan),
                    'quantity' => self::decimal($group->getRawOriginal('qty_hasil')), 'unit' => self::text($group->satuan_hasil_snapshot),
                    'usage' => self::text($group->aturan_pakai, '-'), 'notes' => trim((string) $group->catatan),
                    'ingredients' => $ingredients->map(function ($ingredient) {
                        $structured = $ingredient->isStructuredDose()
                            && collect($ingredient::STRUCTURED_FIELDS)->every(fn ($field) => trim((string) $ingredient->{$field}) !== '');

                        return [
                            'id' => $ingredient->id, 'name' => self::text($ingredient->nama_item_snapshot),
                            // Raw stored value avoids the legacy model accessor's three-place rounding.
                            'quantity' => self::decimal($ingredient->getRawOriginal('qty')), 'unit' => self::text($ingredient->satuan_snapshot),
                            'structured' => $structured,
                            'dose' => $structured
                                ? self::decimal($ingredient->getRawOriginal('dose_value')).' '.$ingredient->dose_unit
                                : self::text($ingredient->dosis, '-'),
                            'strength' => $structured
                                ? self::decimal($ingredient->getRawOriginal('strength_value_snapshot')).' '.$ingredient->strength_unit_snapshot.'/'.$ingredient->strength_denominator_snapshot
                                : null,
                            'dose_note' => $structured ? trim((string) $ingredient->dosis) : '',
                            'notes' => trim((string) $ingredient->catatan_item),
                        ];
                    })->all(),
                ];
            })->all(),
        ];
    }

    private static function text(mixed $value, string $fallback = 'Tidak tercatat'): string
    {
        $value = trim((string) $value);

        return $value === '' ? $fallback : $value;
    }

    private static function decimal(mixed $value): string
    {
        if ($value === null || trim((string) $value) === '') {
            return 'Tidak tercatat';
        }
        try {
            return str_replace('.', ',', (string) BigDecimal::of((string) $value)->stripTrailingZeros());
        } catch (\Throwable) {
            return (string) $value;
        }
    }
}
