<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Satuan;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RacikanFeeMasterIdentityTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_10_06_030000_normalize_racikan_fee_master_identity.php');
    }

    private function legacy(): Item
    {
        $this->seed(RacikanPosMasterSeeder::class);
        $this->migration()->down();
        $fee = Item::findOrFail('JSA_RACIK');
        $fee->update(['nama_item' => 'Jasa Racik', 'satuan' => 'layanan', 'harga_default' => 0]);
        $unit = Satuan::firstOrCreate(['kode' => 'layanan'], ['nama' => 'Layanan']);
        $fee->itemUnits()->update(['satuan_id' => $unit->id]);

        return $fee;
    }

    public function test_new_demo_master_follows_normal_jasa_identity_and_price_stays_configurable(): void
    {
        $this->seed(RacikanPosMasterSeeder::class);
        $fee = Item::findOrFail('JSA010');
        $this->assertSame('JASA RACIK', $fee->nama_item);
        $this->assertSame('jasa', $fee->tipe_item);
        $this->assertSame(10000, $fee->harga_default);
        $this->assertSame('415', $fee->kode_akun_pendapatan);
        $this->assertSame(0, $fee->stok);
        $this->assertSame('jasa', $fee->satuan);
        $this->assertSame('jasa', $fee->sellingUnit()->satuan->kode);
        $this->assertNull(Item::find('JSA_RACIK'));
        $this->assertNull(Item::find('JSA001'));
        $fee->update(['harga_default' => 12500]);
        $this->seed(RacikanPosMasterSeeder::class);
        $this->assertSame(12500, $fee->refresh()->harga_default);
    }

    public function test_migration_moves_all_fk_references_and_preserves_paid_detail_snapshots_and_fee_slot(): void
    {
        $fee = $this->legacy();
        $unitId = $fee->sellingUnit()->id;
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => 'TR-FEE', 'no_transaksi' => 'TR-FEE',
            'tgl_transaksi' => today(), 'subtotal' => 5000, 'total' => 5000, 'status_pembayaran' => 'paid', 'finalized_at' => now()]);
        $id = DB::table('detail_transaksis')->insertGetId(['id_transaksi' => 'TR-FEE', 'id_item' => 'JSA_RACIK',
            'nama_item_snapshot' => 'Jasa Racik', 'satuan_snapshot' => 'layanan', 'harga_satuan' => 5000, 'subtotal' => 5000,
            'qty' => 1, 'kode_akun_pendapatan' => '415', 'source' => 'eresep', 'racikan_component_type' => 'fee',
            'item_type_snapshot' => 'jasa', 'billing_resolution' => 'automatic']);
        // Verify discovery also preserves references outside the current known table list.
        Schema::create('fee_identity_reference_test', function ($table) {
            $table->id();
            $table->string('item_code', 30);
            $table->foreign('item_code')->references('id_item')->on('items')->restrictOnDelete();
        });
        DB::table('fee_identity_reference_test')->insert(['item_code' => 'JSA_RACIK']);
        $before = (array) DB::table('detail_transaksis')->where('id_detail', $id)->first();
        $transactionBefore = (array) DB::table('transaksi_penjualans')->where('id_transaksi', 'TR-FEE')->first();
        $this->migration()->up();
        $after = (array) DB::table('detail_transaksis')->where('id_detail', $id)->first();
        $this->assertSame(array_replace($before, ['id_item' => 'JSA010']), $after);
        $this->assertSame(1, (int) $after['racikan_fee_slot']);
        $this->assertSame($transactionBefore, (array) DB::table('transaksi_penjualans')->where('id_transaksi', 'TR-FEE')->first());
        $this->assertSame('JSA010', DB::table('fee_identity_reference_test')->value('item_code'));
        $this->assertSame($unitId, Item::find('JSA010')->sellingUnit()->id);
        $this->assertSame('unit', Item::find('JSA010')->sellingUnit()->satuan->kode);
        $this->assertSame(10000, Item::find('JSA010')->harga_default);
        $this->assertNull(Item::find('JSA_RACIK'));
        $this->migration()->up(); // Idempotent replay never resets configured prices/snapshots.
        Item::find('JSA010')->update(['harga_default' => 15000]);
        $this->migration()->down();
        $this->assertSame('JSA_RACIK', DB::table('detail_transaksis')->where('id_detail', $id)->value('id_item'));
        $this->assertSame(15000, Item::find('JSA_RACIK')->harga_default);
        $this->migration()->up();
        $this->assertSame('JSA010', DB::table('fee_identity_reference_test')->value('item_code'));
        Schema::drop('fee_identity_reference_test');
    }

    public function test_migration_rejects_occupied_target_without_merging_or_losing_references(): void
    {
        $fee = $this->legacy();
        $before = $fee->getAttributes();
        Item::create(['id_item' => 'JSA010', 'nama_item' => 'Another service', 'tipe_item' => 'jasa', 'harga_default' => 500,
            'stok' => 0, 'kode_akun_pendapatan' => '415']);
        try {
            $this->migration()->up();
            $this->fail('An occupied target must never merge unrelated Items.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('sudah digunakan', $exception->getMessage());
        }
        $this->assertSame($before, $fee->fresh()->getAttributes());
        $this->assertSame('Another service', Item::find('JSA010')->nama_item);
    }

    public function test_seeder_requires_legacy_migration_instead_of_creating_second_fee_identity(): void
    {
        $this->legacy();
        try {
            $this->seed(RacikanPosMasterSeeder::class);
            $this->fail('Legacy master must be migrated first.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('migrasi', $exception->getMessage());
        }
        $this->assertNull(Item::find('JSA010'));
        $this->assertNotNull(Item::find('JSA_RACIK'));
    }
}
