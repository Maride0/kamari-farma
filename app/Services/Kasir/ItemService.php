<?php

namespace App\Services\Kasir;

use App\Models\Coa;
use App\Models\EResepItem;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\RmeLayanan;
use App\Models\RmeLayananMaterial;
use App\Models\Satuan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ItemService
{
    public const PREFERRED_BASE_UNITS = ['tablet', 'kaplet', 'kapsul', 'ml', 'unit'];

    public function create(array $validated, bool $isActiveProvided, bool $isActiveValue): Item
    {
        $validated['id_item'] = $this->generateIdItem($validated['tipe_item'] ?? null);
        $validated['kode_akun_pendapatan'] = $this->resolveKodeAkunPendapatan($validated['tipe_item'] ?? null);
        $validated['is_active'] = $isActiveProvided ? $isActiveValue : true;
        $validated['manual_pos_allowed'] = $this->manualPosAllowed(
            $validated['id_item'],
            $validated['tipe_item'] ?? null,
            (bool) ($validated['manual_pos_allowed'] ?? false),
        );

        return Item::create($validated);
    }

    public function update(Item $item, array $validated, bool $isActiveValue): Item
    {
        $validated['is_active'] = $isActiveValue;
        if (array_key_exists('tipe_item', $validated) || array_key_exists('manual_pos_allowed', $validated)) {
            $validated['manual_pos_allowed'] = $this->manualPosAllowed(
                $item->id_item,
                $validated['tipe_item'] ?? $item->tipe_item,
                (bool) ($validated['manual_pos_allowed'] ?? false),
            );
        }

        if (isset($validated['tipe_item']) && $validated['tipe_item'] !== $item->tipe_item) {
            $validated['kode_akun_pendapatan'] = $this->resolveKodeAkunPendapatan($validated['tipe_item'] ?? null);
        }

        $item->update($validated);

        return $item;
    }

    private function manualPosAllowed(string $itemId, ?string $type, bool $requested): bool
    {
        if (! $requested || $type !== 'jasa') {
            return false;
        }

        if (in_array($itemId, ['JSA001', RacikanPosComponentService::FEE_ITEM_ID], true)) {
            throw ValidationException::withMessages([
                'manual_pos_allowed' => 'Konsultasi dan Jasa Racik tidak dapat dijual manual tanpa RME.',
            ]);
        }

        return true;
    }

    public function toggle(Item $item): Item
    {
        $item->is_active = ! $item->is_active;
        $item->save();

        return $item;
    }

    public function deleteOrArchive(Item $item): bool
    {
        try {
            return DB::transaction(function () use ($item): bool {
                $locked = Item::whereKey($item->id_item)->lockForUpdate()->first();
                if (! $locked) {
                    return true;
                }
                if ($this->hasHistoricalReferences($locked) || $this->isRequiredSystemItem($locked)) {
                    return $this->archiveItem($locked);
                }

                return (bool) $locked->delete();
            });
        } catch (QueryException) {
            $item = Item::find($item->id_item);

            return $item ? $this->archiveItem($item) : true;
        }
    }

    public function bulkDeleteOrArchive(iterable $items): array
    {
        $deletedCount = 0;
        $archivedCount = 0;

        foreach ($items as $item) {
            $deleted = $this->deleteOrArchive($item);
            if ($deleted) {
                $deletedCount++;
            } else {
                $archivedCount++;
            }
        }

        return [$deletedCount, $archivedCount];
    }

    public function hasHistoricalReferences(Item $item): bool
    {
        return $item->detailTransaksis()->exists()
            || EResepItem::where('id_item', $item->id_item)->exists()
            || EResepRacikanIngredient::where('id_item', $item->id_item)->exists()
            || RmeLayanan::where('id_item', $item->id_item)->exists()
            || RmeLayananMaterial::where('id_item', $item->id_item)->exists();
    }

    private function isRequiredSystemItem(Item $item): bool
    {
        return in_array($item->id_item, [
            'JSA001', 'JSA002', 'JSA003', 'JSA004', 'JSA005', 'JSA006', 'JSA007',
            RacikanPosComponentService::FEE_ITEM_ID,
            RacikanPosComponentService::PACKAGING_ITEM_ID,
        ], true);
    }

    public function bulkToggle(iterable $items, bool $isActive): int
    {
        return DB::transaction(function () use ($items, $isActive) {
            foreach ($items as $item) {
                $proposed = clone $item;
                $proposed->is_active = $isActive;
                app(\App\Services\MedicineStrengthService::class)->validate($proposed);
            }
            $count = 0;
            foreach ($items as $item) {
                if ($item->is_active !== $isActive) {
                    $item->is_active = $isActive;
                    $item->save();
                    $count++;
                }
            }

            return $count;
        });
    }

    private function generateIdItem(?string $tipeItem): string
    {
        $prefix = match ($tipeItem) {
            'obat' => 'OBT',
            'jasa' => 'JSA',
            'lainnya' => 'ITM',
            default => 'ITM',
        };

        $existingIds = Item::where('id_item', 'like', $prefix.'%')
            ->pluck('id_item');

        $max = 0;
        foreach ($existingIds as $id) {
            $suffix = substr($id, strlen($prefix));
            if ($suffix !== '' && ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }

        $next = $max + 1;
        $candidate = $prefix.str_pad((string) $next, 3, '0', STR_PAD_LEFT);

        return $candidate;
    }

    private function archiveItem(Item $item): bool
    {
        $item->is_active = false;
        if (! str_starts_with($item->nama_item, '[ARSIP] ')) {
            $item->nama_item = '[ARSIP] '.$item->nama_item;
        }
        $item->save();

        return false;
    }

    private function resolveKodeAkunPendapatan(?string $tipeItem): string
    {
        $mapping = [
            'obat' => '411',
            'jasa' => '412',
            'lainnya' => '417',
        ];

        $kodeAkun = $mapping[$tipeItem] ?? '4101';

        if (! Coa::whereKey($kodeAkun)->exists()) {
            throw ValidationException::withMessages([
                'tipe_item' => 'Akun pendapatan untuk tipe item ini belum tersedia.',
            ]);
        }

        return $kodeAkun;
    }

    public function syncLegacySatuan(Item $item): void
    {
        $defaultUnit = $item->itemUnits()
            ->where('is_default', true)
            ->with('satuan')
            ->first();

        $unitCode = $defaultUnit?->satuan?->kode ?? $item->satuan ?? 'unit';
        $unitCode = strtolower((string) $unitCode);

        if ($unitCode !== ($item->satuan ?? '')) {
            $item->satuan = $unitCode;
            $item->saveQuietly();
        }
    }

    public function serviceUnitCode(Item $item): string
    {
        return 'jasa';
    }

    public function syncServiceUnit(Item $item): void
    {
        $this->syncItemUnitsFromEquivalence($item, $this->serviceUnitCode($item), []);
    }

    /** Change the selling default without replacing existing conversion records. */
    public function selectExistingSellingUnit(Item $item, string $unitCode): void
    {
        $unitCode = strtolower(trim($unitCode));
        $unit = $item->itemUnits()->whereHas('satuan', fn ($query) => $query->where('kode', $unitCode))->first();

        if (! $unit) {
            if (! $item->itemUnits()->exists() && strtolower((string) $item->satuan) === $unitCode) {
                return;
            }

            throw ValidationException::withMessages([
                'satuan_utama' => 'Satuan utama harus dipilih dari unit yang sudah tersedia pada item ini.',
            ]);
        }

        $item->itemUnits()->where('is_default', true)->where('id', '!=', $unit->getKey())->update(['is_default' => false]);
        if (! $unit->is_default) {
            $unit->forceFill(['is_default' => true])->save();
        }
        $this->syncLegacySatuan($item->refresh());
    }

    public function syncItemUnitsFromEquivalence(Item $item, string $utama, array $rows): void
    {
        DB::transaction(function () use ($item, $utama, $rows) {
            $utama = strtolower($utama);
            $rows = collect($rows)
                ->filter(fn ($row) => ! empty($row['satuan']) && ! empty($row['jumlah']))
                ->map(function ($row) {
                    return [
                        'satuan' => strtolower((string) $row['satuan']),
                        'jumlah' => (int) $row['jumlah'],
                    ];
                })
                ->filter(fn ($row) => $row['jumlah'] >= 1)
                ->values();

            $baseUnit = $this->resolveBaseUnitCode($utama, $rows->all());

            $baseSatuan = Satuan::where('kode', $baseUnit)->first();
            $utamaSatuan = Satuan::where('kode', $utama)->first();
            if (! $baseSatuan || ! $utamaSatuan) {
                return;
            }

            $keepIds = [];
            $baseRow = ItemUnit::updateOrCreate(
                [
                    'id_item' => $item->id_item,
                    'satuan_id' => $baseSatuan->id,
                ],
                [
                    'factor_to_base' => 1,
                    'is_default' => false,
                ]
            );
            $keepIds[] = $baseRow->id;

            $factorUtama = 1;
            if ($utama !== $baseUnit) {
                $baseRowData = $rows->firstWhere('satuan', $baseUnit);
                $factorUtama = (int) ($baseRowData['jumlah'] ?? 1);
            }

            $utamaRow = ItemUnit::updateOrCreate(
                [
                    'id_item' => $item->id_item,
                    'satuan_id' => $utamaSatuan->id,
                ],
                [
                    'factor_to_base' => $factorUtama,
                    'is_default' => true,
                ]
            );
            $keepIds[] = $utamaRow->id;

            foreach ($rows as $row) {
                $satuanCode = $row['satuan'];
                $jumlah = (int) $row['jumlah'];
                if ($satuanCode === $utama || $satuanCode === $baseUnit) {
                    continue;
                }
                if ($jumlah <= 0 || $factorUtama % $jumlah !== 0) {
                    throw ValidationException::withMessages([
                        'satuan_lainnya' => 'Konversi satuan tidak konsisten. Periksa kembali jumlah satuan kecil.',
                    ]);
                }

                $factor = (int) ($factorUtama / $jumlah);
                $satuan = Satuan::where('kode', $satuanCode)->first();
                if (! $satuan) {
                    continue;
                }

                $rowUnit = ItemUnit::updateOrCreate(
                    [
                        'id_item' => $item->id_item,
                        'satuan_id' => $satuan->id,
                    ],
                    [
                        'factor_to_base' => $factor,
                        'is_default' => false,
                    ]
                );
                $keepIds[] = $rowUnit->id;
            }

            ItemUnit::where('id_item', $item->id_item)
                ->whereNotIn('id', $keepIds)
                ->delete();

            ItemUnit::where('id_item', $item->id_item)
                ->where('id', '!=', $utamaRow->id)
                ->update(['is_default' => false]);

            $strength = app(\App\Services\MedicineStrengthService::class);
            $strength->clearIfUnsupportedBase($item->fresh());
            $strength->validate($item->fresh());
            $this->syncLegacySatuan($item->refresh());

        });
    }

    /** Resolve the same factor-1 unit that syncItemUnitsFromEquivalence persists. */
    public function resolveBaseUnitCode(string $utama, array $rows = []): string
    {
        $utama = strtolower($utama);
        $rows = collect($rows)
            ->filter(fn ($row) => ! empty($row['satuan']) && ! empty($row['jumlah']))
            ->map(fn ($row) => strtolower((string) $row['satuan']))
            ->values();

        if ($rows->isEmpty()) {
            return $utama;
        }

        return $rows->first(fn ($unit) => in_array($unit, self::PREFERRED_BASE_UNITS, true))
            ?? $rows->first();
    }

    private function ensureItemUnits(Item $item): void
    {
        if ($item->itemUnits()->exists()) {
            return;
        }

        $baseCode = $this->resolveBaseUnit($item);
        $baseSatuan = Satuan::where('kode', $baseCode)->first();
        if (! $baseSatuan) {
            return;
        }

        ItemUnit::updateOrCreate(
            [
                'id_item' => $item->id_item,
                'satuan_id' => $baseSatuan->id,
            ],
            [
                'factor_to_base' => 1,
                'is_default' => true,
            ]
        );

        ItemUnit::where('id_item', $item->id_item)
            ->where('satuan_id', '!=', $baseSatuan->id)
            ->update(['is_default' => false]);

        $package = $this->resolvePackageUnit($item);
        if ($package && $baseCode !== $package['unit']) {
            $packageSatuan = Satuan::where('kode', $package['unit'])->first();
            if ($packageSatuan) {
                ItemUnit::updateOrCreate(
                    [
                        'id_item' => $item->id_item,
                        'satuan_id' => $packageSatuan->id,
                    ],
                    [
                        'factor_to_base' => $package['factor_to_base'],
                        'is_default' => false,
                    ]
                );
            }
        }
    }

    private function resolveBaseUnit(Item $item): string
    {
        if ($item->tipe_item === 'jasa') {
            return 'unit';
        }

        $unit = $this->normalizeUnit($item->satuan);
        $solidUnits = ['tablet', 'kaplet', 'kapsul'];
        $allowedBase = array_merge($solidUnits, ['botol', 'tube', 'ml', 'unit']);

        if (in_array($unit, $allowedBase, true)) {
            return $unit;
        }

        $name = strtoupper((string) $item->nama_item);
        foreach (['TABLET' => 'tablet', 'KAPLET' => 'kaplet', 'KAPSUL' => 'kapsul'] as $needle => $base) {
            if (str_contains($name, $needle)) {
                return $base;
            }
        }

        return 'unit';
    }

    private function resolvePackageUnit(Item $item): ?array
    {
        $name = strtoupper((string) $item->nama_item);

        foreach (['STRIP' => 'strip', 'BLISTER' => 'blister'] as $term => $unit) {
            if (preg_match('/\\b'.$term.'\\b(?:\\s+ISI)?\\s*(\\d+)/', $name, $matches)) {
                $size = (int) $matches[1];

                return $size > 1 ? ['unit' => $unit, 'factor_to_base' => $size] : null;
            }
            if (preg_match('/\\b'.$term.'\\b/', $name)) {
                return ['unit' => $unit, 'factor_to_base' => 10];
            }
        }

        return null;
    }

    private function normalizeUnit(?string $unit): string
    {
        return strtolower(trim((string) $unit));
    }
}
