<?php

namespace Database\Seeders;

use App\Models\Coa;
use App\Models\Item;
use Illuminate\Database\Seeder;
use RuntimeException;

class ItemSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/items.json');

        if (! file_exists($path)) {
            throw new RuntimeException("Items seed file not found at {$path}. Export your items to JSON first.");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Unable to read items seed file at {$path}.");
        }

        try {
            $items = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException("Invalid JSON in items seed file at {$path}.");
        }

        if (! is_array($items)) {
            throw new RuntimeException("Items seed file must contain a JSON array at {$path}.");
        }

        $requiredKeys = [
            'id_item',
            'nama_item',
            'tipe_item',
            'satuan',
            'harga_default',
            'kode_akun_pendapatan',
            'is_active',
        ];

        $kodeAkunList = [];

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                throw new RuntimeException("Item entry at index {$index} must be an object.");
            }

            foreach ($requiredKeys as $key) {
                if (! array_key_exists($key, $item)) {
                    throw new RuntimeException("Missing key '{$key}' in item entry at index {$index}.");
                }
            }

            $kodeAkunList[] = $item['kode_akun_pendapatan'];
        }

        $kodeAkunList = array_values(array_unique($kodeAkunList));
        $existingCodes = Coa::whereIn('kode_akun', $kodeAkunList)->pluck('kode_akun')->all();
        $missingCodes = array_values(array_diff($kodeAkunList, $existingCodes));

        if ($missingCodes !== []) {
            $missing = implode(', ', $missingCodes);
            throw new RuntimeException("Missing required COA codes for items: {$missing}.");
        }

        foreach ($items as $item) {
            Item::updateOrCreate(
                ['id_item' => $item['id_item']],
                [
                    'nama_item' => $item['nama_item'],
                    'tipe_item' => $item['tipe_item'],
                    'satuan' => $item['satuan'],
                    'harga_default' => (int) $item['harga_default'],
                    'kode_akun_pendapatan' => $item['kode_akun_pendapatan'],
                    'is_active' => (bool) $item['is_active'],
                ]
            );
        }
    }
}
