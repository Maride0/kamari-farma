<?php

namespace Database\Seeders;

use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Satuan;
use Illuminate\Database\Seeder;

class ItemUnitSeeder extends Seeder
{
    public function run(): void
    {
        $satuanMap = Satuan::query()
            ->get()
            ->keyBy('kode');

        Item::query()->chunk(200, function ($items) use ($satuanMap) {
            foreach ($items as $item) {
                // Racikan masters use explicitly configured units, not legacy
                // name inference. Preserve them on subsequent database seeding.
                $racikanMaster = in_array($item->id_item, [\App\Services\Kasir\RacikanPosComponentService::FEE_ITEM_ID, \App\Services\Kasir\RacikanPosComponentService::PACKAGING_ITEM_ID], true)
                    || ($item->tipe_item === 'lainnya' && strtolower(trim($item->nama_item)) === 'kertas perkamen');
                if ($racikanMaster && $item->itemUnits()->exists()) {
                    continue;
                }
                $baseCode = $this->resolveClinicalBaseUnit($item);
                $baseSatuan = $satuanMap->get($baseCode);
                if (! $baseSatuan) {
                    continue;
                }

                $package = $this->resolvePackageUnit($item);
                $sellingCode = $this->normalizeUnit($item->satuan);
                if ($sellingCode === '' || $sellingCode === $baseCode) {
                    $sellingCode = $baseCode;
                }

                ItemUnit::updateOrCreate(
                    [
                        'id_item' => $item->id_item,
                        'satuan_id' => $baseSatuan->id,
                    ],
                    [
                        'factor_to_base' => 1,
                        'is_default' => $sellingCode === $baseCode,
                    ]
                );

                ItemUnit::where('id_item', $item->id_item)
                    ->where('satuan_id', '!=', $baseSatuan->id)
                    ->update(['is_default' => false]);

                if ($package && $baseCode !== $package['unit']) {
                    $packageSatuan = $satuanMap->get($package['unit']);
                    if ($packageSatuan) {
                        ItemUnit::updateOrCreate(
                            [
                                'id_item' => $item->id_item,
                                'satuan_id' => $packageSatuan->id,
                            ],
                            [
                                'factor_to_base' => $package['factor_to_base'],
                                'is_default' => $sellingCode === $package['unit'],
                            ]
                        );
                    }
                }
            }
        });
    }

    private function resolveClinicalBaseUnit(Item $item): string
    {
        if ($item->tipe_item === 'jasa') {
            return 'unit';
        }

        $unit = $this->normalizeUnit($item->satuan);
        $solidUnits = ['tablet', 'kaplet', 'kapsul'];
        $allowedBase = array_merge($solidUnits, ['botol', 'tube', 'ml', 'unit', 'pcs', 'pasang', 'lembar']);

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
