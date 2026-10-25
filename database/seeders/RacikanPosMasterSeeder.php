<?php

namespace Database\Seeders;

use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Satuan;
use App\Services\Kasir\RacikanPosComponentService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RacikanPosMasterSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            foreach (['415' => 'Pendapatan Jasa Racik', '416' => 'Penjualan Bahan Kemasan'] as $code => $name) {
                $headerCode = CoaHeader::CANONICAL_HEADERS[$code];
                $definition = CoaHeader::DEFINITIONS[$headerCode];
                $header = CoaHeader::firstOrCreate(['code' => $headerCode], [
                    'name' => $definition['name'], 'normal_balance' => $definition['normal_balance'],
                ]);
                $account = Coa::firstOrCreate(['kode_akun' => (string) $code], [
                    'nama_akun' => $name, 'tipe' => 'pendapatan', 'header_akun' => $header->name, 'header_id' => $header->id,
                ]);
                if ($account->nama_akun !== $name || $account->tipe !== 'pendapatan') {
                    throw new RuntimeException('Kode akun racikan sudah digunakan untuk akun lain: '.$code);
                }
            }
            if (Item::whereKey('JSA_RACIK')->exists()) {
                throw new RuntimeException('Jalankan migrasi normalisasi Jasa Racik sebelum seeding master.');
            }
            $fee = Item::firstOrCreate(['id_item' => RacikanPosComponentService::FEE_ITEM_ID], [
                'nama_item' => 'JASA RACIK', 'tipe_item' => 'jasa', 'satuan' => 'jasa',
                'harga_default' => 10000, 'stok' => 0, 'kode_akun_pendapatan' => '415', 'is_active' => true,
                'manual_pos_allowed' => false,
            ]);
            if ($fee->tipe_item !== 'jasa' || strtoupper(trim($fee->nama_item)) !== 'JASA RACIK') {
                throw new RuntimeException('Identitas Jasa Racik sudah digunakan untuk Item lain.');
            }
            if ($fee->manual_pos_allowed) {
                $fee->update(['manual_pos_allowed' => false]);
            }
            $this->createUnitForNewItem($fee, 'jasa');

            if (Item::whereKey('ITM_PERKAMEN')->exists()) {
                throw new RuntimeException('Jalankan migrasi normalisasi kemasan sebelum seeding master.');
            }
            $packaging = Item::find(RacikanPosComponentService::PACKAGING_ITEM_ID);
            if (! $packaging && Item::whereRaw('LOWER(TRIM(nama_item)) = ?', ['kertas perkamen'])->exists()) {
                throw new RuntimeException('Kertas Perkamen sudah memakai kode lain. Periksa identitas master; seeder tidak membuat duplikat.');
            }
            $packaging ??= Item::create([
                'id_item' => RacikanPosComponentService::PACKAGING_ITEM_ID,
                'nama_item' => 'Kertas Perkamen', 'tipe_item' => 'lainnya', 'satuan' => 'lembar',
                // Demo starting stock: 1000 base sheets, not selling packages.
                'harga_default' => 500, 'stok' => 1000, 'kode_akun_pendapatan' => '416', 'is_active' => true,
            ]);
            if ($packaging->tipe_item !== 'lainnya' || strtolower(trim($packaging->nama_item)) !== 'kertas perkamen') {
                throw new RuntimeException('Identitas ITM005 sudah digunakan untuk Item lain.');
            }
            // Preserve administrator prices, stock, active state, and unit configuration.
            if ($packaging->kode_akun_pendapatan !== '416') {
                $packaging->update(['kode_akun_pendapatan' => '416']);
            }
            $this->createUnitForNewItem($packaging, 'lembar');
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
