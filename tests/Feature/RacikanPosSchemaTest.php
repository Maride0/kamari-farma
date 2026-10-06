<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\TransaksiPenjualan;
use App\Services\Kasir\PosCartService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RacikanPosSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const DETAIL_COLUMNS = [
        'e_resep_racikan_ingredient_id', 'e_resep_racikan_id',
        'racikan_component_type', 'stock_factor_snapshot', 'item_type_snapshot',
        'billing_resolution', 'racikan_fee_slot',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Coa::create(['kode_akun' => 'R1-REV', 'nama_akun' => 'Schema revenue', 'tipe' => 'revenue']);
        Item::create([
            'id_item' => 'R1-ITEM', 'nama_item' => 'Schema item', 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 100,
            'kode_akun_pendapatan' => 'R1-REV', 'is_active' => true,
        ]);
        $this->transaction('TRX-A');
        $this->transaction('TRX-B');
        EResep::create(['id_eresep' => 'ER-R1', 'tgl_eresep' => today()]);
        foreach (['RAC-A', 'RAC-B'] as $id) {
            EResepRacikan::create([
                'id_racikan' => $id, 'id_eresep' => 'ER-R1', 'nama_racikan' => $id,
                'qty_hasil' => 5, 'satuan_hasil_snapshot' => 'bungkus', 'urutan' => 1,
            ]);
        }
    }

    public function test_legacy_detail_has_all_new_fields_null(): void
    {
        $this->assertNullProvenance($this->detail()->refresh());
    }

    public function test_ingredient_fk_and_navigation_accept_valid_source(): void
    {
        $ingredient = $this->ingredient();
        $detail = $this->ingredientDetail($ingredient);
        $this->assertSame($ingredient->id, $detail->racikanIngredient->id);
        $this->assertSame('ER-R1', $detail->racikanIngredient->racikan->eresep->id_eresep);
        $this->assertNull($detail->e_resep_racikan_id);
        $this->assertSame('0.500', $ingredient->refresh()->qty);
    }

    public function test_ingredient_fk_rejects_nonexistent_source(): void
    {
        $this->expectException(QueryException::class);
        $this->detail(['e_resep_racikan_ingredient_id' => 999999]);
    }

    public function test_same_ingredient_cannot_repeat_in_one_transaction(): void
    {
        $ingredient = $this->ingredient();
        $this->ingredientDetail($ingredient);
        $this->expectException(QueryException::class);
        $this->ingredientDetail($ingredient);
    }

    public function test_same_ingredient_can_be_used_in_different_transactions(): void
    {
        $ingredient = $this->ingredient();
        $this->ingredientDetail($ingredient);
        $this->ingredientDetail($ingredient, 'TRX-B');
        $this->assertSame(2, DetailTransaksi::count());
    }

    public function test_same_item_can_have_different_ingredient_sources_in_one_transaction(): void
    {
        $this->ingredientDetail($this->ingredient());
        $this->ingredientDetail($this->ingredient());
        $this->assertSame(2, DetailTransaksi::where('id_item', 'R1-ITEM')->count());
    }

    public function test_packaging_fk_and_navigation_accept_valid_group(): void
    {
        $detail = $this->packaging();
        $this->assertSame('RAC-A', $detail->packagingRacikan->id_racikan);
        $this->assertSame('ER-R1', $detail->packagingRacikan->eresep->id_eresep);
        $this->assertNull($detail->e_resep_racikan_ingredient_id);
    }

    public function test_packaging_fk_rejects_nonexistent_group(): void
    {
        $this->expectException(QueryException::class);
        $this->packaging('MISSING');
    }

    public function test_packaging_source_tuple_cannot_repeat(): void
    {
        $this->packaging();
        $this->expectException(QueryException::class);
        $this->packaging();
    }

    public function test_same_packaging_item_can_be_used_by_another_group(): void
    {
        $this->packaging();
        $this->packaging('RAC-B');
        $this->assertSame(2, DetailTransaksi::count());
    }

    public function test_packaging_source_can_be_used_in_another_transaction(): void
    {
        $this->packaging();
        $this->packaging('RAC-A', 'TRX-B');
        $this->assertSame(2, DetailTransaksi::count());
    }

    public function test_fee_slot_is_generated_and_unique_per_transaction(): void
    {
        $this->assertSame(1, $this->detail(['racikan_component_type' => 'fee'])->refresh()->racikan_fee_slot);
        $this->expectException(QueryException::class);
        $this->detail(['racikan_component_type' => 'fee']);
    }

    public function test_nonfee_null_slots_do_not_conflict(): void
    {
        foreach ([null, 'ingredient', 'packaging'] as $type) {
            $this->assertNull($this->detail(['racikan_component_type' => $type])->refresh()->racikan_fee_slot);
        }
        $this->assertSame(3, DetailTransaksi::count());
    }

    public function test_fee_slots_can_be_used_in_different_transactions(): void
    {
        foreach (['TRX-A', 'TRX-B'] as $id) {
            $this->assertSame(1, $this->detail(['id_transaksi' => $id, 'racikan_component_type' => 'fee'])->refresh()->racikan_fee_slot);
        }
    }

    public function test_changing_component_to_fee_cannot_bypass_uniqueness(): void
    {
        $this->detail(['racikan_component_type' => 'fee']);
        $detail = $this->detail();
        $this->expectException(QueryException::class);
        $detail->update(['racikan_component_type' => 'fee']);
    }

    public function test_generated_slot_cannot_be_overridden_with_null(): void
    {
        $this->expectException(QueryException::class);
        DB::table('detail_transaksis')->where('id_detail', $this->detail()->id_detail)
            ->update(['racikan_component_type' => 'fee', 'racikan_fee_slot' => null]);
    }

    public function test_referenced_ingredient_cannot_be_deleted(): void
    {
        $ingredient = $this->ingredient();
        $this->ingredientDetail($ingredient);
        $this->expectException(QueryException::class);
        $ingredient->delete();
    }

    public function test_group_cascade_cannot_delete_referenced_ingredient(): void
    {
        $this->ingredientDetail($this->ingredient());
        $this->expectException(QueryException::class);
        EResepRacikan::findOrFail('RAC-A')->delete();
    }

    public function test_packaging_reference_prevents_group_deletion(): void
    {
        $this->packaging();
        $this->expectException(QueryException::class);
        EResepRacikan::findOrFail('RAC-A')->delete();
    }

    public function test_unreferenced_draft_group_deletion_cascades_ingredients(): void
    {
        $ingredient = $this->ingredient();
        $this->assertSame('draft', EResep::findOrFail('ER-R1')->status_eresep);
        EResepRacikan::findOrFail('RAC-A')->delete();
        $this->assertNull($ingredient->fresh());
        $this->assertNotNull(EResepRacikan::find('RAC-B'));
    }

    public function test_ordinary_prescription_details_remain_valid_and_keep_set_null_policy(): void
    {
        $source = EResepItem::create(['id_eresep' => 'ER-R1', 'id_item' => 'R1-ITEM', 'qty' => 1]);
        $detail = $this->detail(['source' => 'eresep', 'eresep_item_id' => $source->id]);
        $this->assertSame($source->id, $detail->eResepItem->id);
        $this->assertNullProvenance($detail->refresh());
        $source->delete();
        $this->assertNull($detail->refresh()->eresep_item_id);
        $this->assertSame('R1-ITEM', $detail->id_item);
    }

    public function test_manual_details_remain_valid(): void
    {
        $detail = $this->detail(['source' => 'manual']);
        $this->assertSame('manual', $detail->source);
        $this->assertNullProvenance($detail->refresh());
    }

    public function test_rme_service_details_remain_valid(): void
    {
        Pasien::create(['id_pasien' => 'PS-R1', 'no_rm' => 'RM-R1', 'nama_pasien' => 'Schema patient',
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        Rme::create(['id_rme' => 'RME-R1', 'id_pasien' => 'PS-R1', 'tgl_kunjungan' => today()]);
        $source = RmeLayanan::create(['id_rme' => 'RME-R1', 'jenis_layanan' => 'tindakan',
            'nama_layanan' => 'Schema service', 'qty' => 1, 'tarif' => 1000]);
        $detail = $this->detail(['rme_layanan_id' => $source->id]);
        $this->assertSame($source->id, $detail->rmeLayanan->id);
        $this->assertNullProvenance($detail->refresh());
    }

    public function test_resolution_marker_defaults_null_independently_of_prescription_attachment(): void
    {
        $transaction = TransaksiPenjualan::findOrFail('TRX-A');
        $this->assertNull($transaction->racikan_pos_resolved_at);
        $transaction->update(['id_eresep' => 'ER-R1']);
        $this->assertNull($transaction->refresh()->racikan_pos_resolved_at);
    }

    public function test_resolution_marker_can_be_persisted_and_cast_without_attaching_prescription(): void
    {
        $transaction = TransaksiPenjualan::findOrFail('TRX-A');
        $transaction->update(['racikan_pos_resolved_at' => '2026-10-06 12:00:00']);
        $this->assertSame('2026-10-06 12:00:00', $transaction->refresh()->racikan_pos_resolved_at->format('Y-m-d H:i:s'));
        $this->assertNull($transaction->id_eresep);
    }

    public function test_ordinary_import_and_retry_leave_racikan_foundation_fields_unset(): void
    {
        $prescription = EResep::findOrFail('ER-R1');
        $prescription->forceFill(['status_eresep' => 'final', 'source' => 'external'])->save();
        $source = EResepItem::create(['id_eresep' => 'ER-R1', 'id_item' => 'R1-ITEM',
            'qty' => 2, 'satuan_snapshot' => 'tablet']);
        $transaction = TransaksiPenjualan::findOrFail('TRX-A');
        $cart = app(PosCartService::class);
        $this->assertSame(1, $cart->attachEresep($transaction, 'ER-R1', [$source->id]));
        $this->assertSame(0, $cart->attachEresep($transaction->refresh(), 'ER-R1', [$source->id]));
        $detail = $transaction->detailTransaksis()->sole();
        $this->assertNullProvenance($detail);
        $this->assertSame(2, $detail->qty);
        $this->assertSame(2000, $detail->subtotal);
        $this->assertNull($transaction->refresh()->racikan_pos_resolved_at);
        $this->assertSame(100, Item::findOrFail('R1-ITEM')->stok);
    }

    public function test_snapshot_fields_are_nullable_and_integer_cast_preserves_whole_sold_quantity(): void
    {
        $detail = $this->detail(['stock_factor_snapshot' => '10', 'item_type_snapshot' => 'obat',
            'billing_resolution' => 'manual']);
        $this->assertSame(10, $detail->refresh()->stock_factor_snapshot);
        $this->assertSame(1, $detail->qty);
        $this->assertSame('obat', $detail->item_type_snapshot);
        $this->assertSame('manual', $detail->billing_resolution);
        $this->assertSame(100, Item::findOrFail('R1-ITEM')->stok);
    }

    public function test_rollback_and_upgrade_preserve_legacy_rows_and_existing_constraints(): void
    {
        $detail = $this->detail();
        $migration = require database_path('migrations/2026_10_06_000000_add_racikan_pos_provenance_foundation.php');
        $migration->down();
        foreach (self::DETAIL_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('detail_transaksis', $column));
        }
        $this->assertFalse(Schema::hasColumn('transaksi_penjualans', 'racikan_pos_resolved_at'));
        $this->assertTrue(Schema::hasColumn('detail_transaksis', 'eresep_item_id'));
        $this->assertTrue(Schema::hasIndex('detail_transaksis', 'detail_transaksi_rme_layanan_unique'));
        $this->assertSame('R1-ITEM', $detail->refresh()->id_item);
        $migration->up();
        $this->assertNullProvenance($detail->refresh());
        $this->assertNull(TransaksiPenjualan::findOrFail('TRX-A')->racikan_pos_resolved_at);
        $this->ingredientDetail($this->ingredient());
        $this->assertSame(1, $this->detail(['racikan_component_type' => 'fee'])->refresh()->racikan_fee_slot);
    }

    private function transaction(string $id): TransaksiPenjualan
    {
        return TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id,
            'tgl_transaksi' => today(), 'subtotal' => 0, 'diskon' => 0, 'total' => 0]);
    }

    private function ingredient(): EResepRacikanIngredient
    {
        return EResepRacikanIngredient::create(['id_racikan' => 'RAC-A', 'id_item' => 'R1-ITEM',
            'nama_item_snapshot' => 'Clinical item', 'satuan_snapshot' => 'tablet', 'qty' => '0.5', 'urutan' => 1]);
    }

    private function detail(array $attributes = []): DetailTransaksi
    {
        return DetailTransaksi::create(array_merge([
            'id_transaksi' => 'TRX-A', 'id_item' => 'R1-ITEM', 'qty' => 1,
            'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => 'R1-REV', 'source' => 'manual',
        ], $attributes));
    }

    private function ingredientDetail(EResepRacikanIngredient $ingredient, string $transaction = 'TRX-A'): DetailTransaksi
    {
        return $this->detail(['id_transaksi' => $transaction, 'source' => 'eresep',
            'racikan_component_type' => 'ingredient', 'e_resep_racikan_ingredient_id' => $ingredient->id]);
    }

    private function packaging(string $group = 'RAC-A', string $transaction = 'TRX-A'): DetailTransaksi
    {
        return $this->detail(['id_transaksi' => $transaction, 'source' => 'eresep',
            'racikan_component_type' => 'packaging', 'e_resep_racikan_id' => $group]);
    }

    private function assertNullProvenance(DetailTransaksi $detail): void
    {
        foreach (self::DETAIL_COLUMNS as $column) {
            $this->assertNull($detail->{$column}, $column);
        }
    }
}
