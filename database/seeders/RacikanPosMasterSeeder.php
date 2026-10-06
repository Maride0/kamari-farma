<?php

namespace Database\Seeders;

use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Satuan;
use App\Models\Setting;
use App\Services\Kasir\RacikanPosComponentService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RacikanPosMasterSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $header = CoaHeader::firstOrCreate(['code' => '4'], ['name' => 'Pendapatan', 'normal_balance' => 'K']);
            foreach (['415' => 'Pendapatan Jasa Racik', '416' => 'Penjualan Bahan Kemasan'] as $code => $name) {
                $account = Coa::firstOrCreate(['kode_akun' => (string) $code], [
                    'nama_akun' => $name, 'tipe' => 'pendapatan', 'header_akun' => 'Pendapatan', 'header_id' => $header->id,
                ]);
                if ($account->nama_akun !== $name || $account->tipe !== 'pendapatan') {
                    throw new RuntimeException('Kode akun racikan sudah digunakan untuk akun lain: '.$code);
                }
            }
            if (Item::whereKey('JSA_RACIK')->exists()) {
                throw new RuntimeException('Jalankan migrasi normalisasi Jasa Racik sebelum seeding master.');
            }
            $fee = Item::firstOrCreate(['id_item' => RacikanPosComponentService::FEE_ITEM_ID], [
                'nama_item' => 'JASA RACIK', 'tipe_item' => 'jasa', 'satuan' => null,
                'harga_default' => 10000, 'stok' => 0, 'kode_akun_pendapatan' => '415', 'is_active' => true,
            ]);
            if ($fee->tipe_item !== 'jasa' || strtoupper(trim($fee->nama_item)) !== 'JASA RACIK') {
                throw new RuntimeException('Identitas Jasa Racik sudah digunakan untuk Item lain.');
            }
            $this->createUnitForNewItem($fee, 'unit');

            // Reuse a suitable existing master instead of matching arbitrary notes
            // or manufacturing a second packaging identity. Ambiguity stays manual.
            $existing = Item::where('tipe_item', 'lainnya')->where('is_active', true)
                ->whereRaw('LOWER(TRIM(nama_item)) = ?', ['kertas perkamen'])->exists();
            if (! $existing) {
                $packaging = Item::firstOrCreate(['id_item' => 'ITM_PERKAMEN'], [
                    'nama_item' => 'Kertas Perkamen', 'tipe_item' => 'lainnya', 'satuan' => 'lembar',
                    'harga_default' => 0, 'stok' => 0, 'kode_akun_pendapatan' => '416', 'is_active' => true,
                ]);
                if ($packaging->tipe_item !== 'lainnya' || $packaging->nama_item !== 'Kertas Perkamen') {
                    throw new RuntimeException('Identitas Kertas Perkamen sudah digunakan untuk Item lain.');
                }
                $this->createUnitForNewItem($packaging, 'lembar');
            }
            Setting::firstOrCreate(['key' => 'racikan_packaging_mappings'], ['value' => '{}']);
        });
    }

    private function createUnitForNewItem(Item $item, string $code): void
    {
        if (! $item->wasRecentlyCreated) {
            return;
        }
        $unit = Satuan::firstOrCreate(['kode' => $code], ['nama' => ucfirst($code)]);
        ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => 1, 'is_default' => true]);
    }
}
