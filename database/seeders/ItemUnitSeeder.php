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
                $baseCode = $this->resolveBaseUnit($item);
                $baseSatuan = $satuanMap->get($baseCode);
                if (! $baseSatuan) {
                    continue;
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

                $stripFactor = $this->resolveStripFactor($item);
                if ($stripFactor > 1 && $baseCode !== 'strip') {
                    $stripSatuan = $satuanMap->get('strip');
                    if ($stripSatuan) {
                        ItemUnit::updateOrCreate(
                            [
                                'id_item' => $item->id_item,
                                'satuan_id' => $stripSatuan->id,
                            ],
                            [
                                'factor_to_base' => $stripFactor,
                                'is_default' => false,
                            ]
                        );
                    }
                }
            }
        });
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

    private function resolveStripFactor(Item $item): int
    {
        $name = strtoupper((string) $item->nama_item);

        if (preg_match('/(STRIP|BLISTER|ISI)\\s*(\\d+)/', $name, $matches)) {
            $size = (int) $matches[2];
            return $size > 1 ? $size : 1;
        }

        if (str_contains($name, 'STRIP') || str_contains($name, 'BLISTER')) {
            return 10;
        }

        return 1;
    }

    private function normalizeUnit(?string $unit): string
    {
        return strtolower(trim((string) $unit));
    }
}
