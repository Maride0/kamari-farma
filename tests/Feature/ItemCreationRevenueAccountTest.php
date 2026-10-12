<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Item;
use App\Services\Kasir\ItemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ItemCreationRevenueAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_obat_lainnya_and_jasa_use_the_current_revenue_account_mapping(): void
    {
        $this->coa('411', 'Penjualan Obat');
        $this->coa('412', 'Pendapatan Jasa Konsultasi');
        $this->coa('417', 'Penjualan Bahan/Alat Medis');
        $service = app(ItemService::class);

        $obat = $service->create($this->payload('obat'), true, true);
        $lainnya = $service->create($this->payload('lainnya'), true, true);
        $jasa = $service->create($this->payload('jasa'), true, true);

        $this->assertSame('411', $obat->kode_akun_pendapatan);
        $this->assertSame('417', $lainnya->kode_akun_pendapatan);
        $this->assertSame('412', $jasa->kode_akun_pendapatan);
        $this->assertDatabaseHas('items', ['id_item' => $lainnya->id_item, 'kode_akun_pendapatan' => '417']);
    }

    public function test_missing_revenue_account_fails_without_creating_the_item(): void
    {
        Coa::whereKey('417')->delete();
        $this->coa('412', 'Pendapatan Jasa Konsultasi');

        try {
            app(ItemService::class)->create($this->payload('lainnya'), true, true);
            $this->fail('An item must not be created without its revenue account.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tipe_item', $exception->errors());
        }

        $this->assertDatabaseCount('items', 0);
    }

    public function test_edit_preserves_custom_account_and_type_change_uses_new_default(): void
    {
        $this->coa('411', 'Penjualan Obat');
        $this->coa('417', 'Penjualan Bahan/Alat Medis');
        $this->coa('499', 'Custom revenue');
        $service = app(ItemService::class);
        $item = $service->create($this->payload('lainnya'), true, true);
        $item->update(['kode_akun_pendapatan' => '499']);
        $service->update($item, $this->payload('lainnya'), true);
        $this->assertSame('499', $item->fresh()->kode_akun_pendapatan);
        $service->update($item, ['nama_item' => 'Edited'], true);
        $this->assertSame('499', $item->fresh()->kode_akun_pendapatan);
        $service->update($item, $this->payload('obat'), true);
        $this->assertSame('411', $item->fresh()->kode_akun_pendapatan);
        $service->update($item, $this->payload('lainnya'), true);
        $this->assertSame('417', $item->fresh()->kode_akun_pendapatan);
    }

    public function test_material_migration_is_bounded_and_preserves_historical_snapshots(): void
    {
        (new \Database\Seeders\CoaSeeder())->run();
        (new \Database\Seeders\RacikanPosMasterSeeder())->run();
        $names = ['Masker Nebulizer Dewasa', 'Sarung Tangan Medis', 'Spuit', 'Kasa Steril'];
        foreach ($names as $i => $name) {
            Item::create(array_merge($this->payload('lainnya'), [
                'id_item' => 'MAT-'.$i, 'nama_item' => $name, 'kode_akun_pendapatan' => '411',
            ]));
        }
        foreach (['custom' => ['lainnya', 'Spuit', '416'], 'unrelated' => ['lainnya', 'Custom item', '411'],
            'medicine' => ['obat', 'Spuit', '411'], 'service' => ['jasa', 'Spuit', '412']] as $id => [$type, $name, $account]) {
            Item::create(array_merge($this->payload($type), ['id_item' => $id, 'nama_item' => $name, 'kode_akun_pendapatan' => $account]));
        }
        $trx = \App\Models\TransaksiPenjualan::create([
            'id_transaksi' => 'HIST-MAT', 'no_transaksi' => 'HIST-MAT', 'tgl_transaksi' => now(),
            'subtotal' => 15000, 'diskon' => 0, 'total' => 15000, 'status_pembayaran' => 'paid', 'finalized_at' => now(),
        ]);
        \App\Models\DetailTransaksi::create([
            'id_transaksi' => $trx->id_transaksi, 'id_item' => 'MAT-0', 'nama_item_snapshot' => $names[0],
            'satuan_snapshot' => 'pcs', 'qty' => 1, 'harga_satuan' => 15000, 'subtotal' => 15000,
            'kode_akun_pendapatan' => '411', 'source' => 'manual',
        ]);
        foreach (['111' => 'D', '411' => 'K'] as $code => $side) {
            \App\Models\JurnalEntry::create(['tgl_jurnal' => now(), 'ref_type' => 'payment',
                'ref_id' => 'HIST-PAY', 'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => 15000]);
        }
        $before = $this->historicalSnapshot();
        $migration = require database_path('migrations/2026_10_12_000000_classify_medical_material_revenue.php');
        $migration->up();
        $migration->up();
        foreach ($names as $i => $name) {
            $this->assertSame('417', Item::findOrFail('MAT-'.$i)->kode_akun_pendapatan);
        }
        foreach (['custom' => '416', 'unrelated' => '411', 'medicine' => '411', 'service' => '412',
            'ITM005' => '416', 'JSA010' => '415'] as $id => $account) {
            $this->assertSame($account, Item::findOrFail($id)->kode_akun_pendapatan);
        }
        $this->assertEquals($before, $this->historicalSnapshot());
        $this->assertSame('K', Coa::findOrFail('417')->normalBalance());
        $this->assertSame('aktif', Coa::findOrFail('417')->status);
        $migration->down();
        $this->assertEquals($before, $this->historicalSnapshot());
        $this->assertSame('417', Item::findOrFail('MAT-0')->kode_akun_pendapatan);
    }

    public function test_occupied_account_code_aborts_without_changing_materials(): void
    {
        $this->coa('411', 'Penjualan Obat');
        Coa::findOrFail('417')->update(['nama_akun' => 'Unrelated account']);
        $item = Item::create(array_merge($this->payload('lainnya'), [
            'id_item' => 'COLLISION', 'nama_item' => 'Spuit', 'kode_akun_pendapatan' => '411',
        ]));
        $migration = require database_path('migrations/2026_10_12_000000_classify_medical_material_revenue.php');
        try {
            $migration->up();
            $this->fail('An occupied code must not be overwritten.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('417', $exception->getMessage());
        }
        $this->assertSame('Unrelated account', Coa::findOrFail('417')->nama_akun);
        $this->assertSame('411', $item->fresh()->kode_akun_pendapatan);
    }

    private function historicalSnapshot(): array
    {
        return [
            \Illuminate\Support\Facades\DB::table('transaksi_penjualans')->get()->toArray(),
            \Illuminate\Support\Facades\DB::table('detail_transaksis')->get()->toArray(),
            \Illuminate\Support\Facades\DB::table('jurnal_entries')->get()->toArray(),
        ];
    }

    private function payload(string $type): array
    {
        return [
            'nama_item' => 'Item '.strtoupper($type),
            'tipe_item' => $type,
            'satuan' => 'pcs',
            'harga_default' => 15000,
            'stok' => 20,
        ];
    }

    private function coa(string $code, string $name): void
    {
        Coa::updateOrCreate(['kode_akun' => $code], [
            'nama_akun' => $name,
            'tipe' => 'pendapatan',
        ]);
    }
}
