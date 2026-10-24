<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepRacikan;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Services\Kasir\ClinicalVisitStockPreflight;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicalVisitImportCompletenessTest extends TestCase
{
    use RefreshDatabase;

    private Rme $rme;

    private EResep $rx;

    private TransaksiPenjualan $trx;

    private EResepRacikan $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $cashier = Kasir::firstOrFail();
        $this->actingAs($cashier->user);
        $this->rme = Rme::create(['id_rme' => 'A2-RME', 'id_pasien' => Pasien::firstOrFail()->id_pasien,
            'id_dokter' => Dokter::firstOrFail()->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
        $this->rx = EResep::create(['id_eresep' => 'A2-RX', 'id_rme' => $this->rme->id_rme, 'id_pasien' => $this->rme->id_pasien, 'tgl_eresep' => today()]);
        $this->rx->forceFill(['status_eresep' => 'final', 'source' => 'internal'])->save();
        foreach (['JSA001' => 10000, 'JSA002' => 35000, 'JSA010' => 1000, 'ITM001' => 1000, 'ITM004' => 500, 'ITM005' => 10, 'OBT039' => 100, 'OBT036' => 200] as $id => $price) {
            $item = Item::findOrFail($id);
            $base = $item->itemUnits()->where('factor_to_base', 1)->sole();
            $item->itemUnits()->update(['is_default' => false]);
            $base->refresh()->update(['is_default' => true]);
            $item->update(['harga_default' => $price, 'stok' => 100]);
        }
        $service = $this->rme->layanan()->create(['id_item' => 'JSA002', 'nama_layanan' => 'TINDAKAN: NEBULIZER',
            'jenis_layanan' => 'tindakan', 'qty' => 1, 'tarif' => 35000, 'kode_akun_pendapatan_snapshot' => Item::find('JSA002')->kode_akun_pendapatan]);
        foreach (['ITM001' => 'pcs', 'ITM004' => 'pasang'] as $id => $unit) {
            $service->materials()->create([
                'id_item' => $id, 'nama_item_snapshot' => Item::find($id)->nama_item, 'qty' => '1', 'satuan_snapshot' => $unit, 'urutan' => 1]);
        }
        $lab = Item::where('tipe_item', 'jasa')->where('kode_akun_pendapatan', '413')->firstOrFail();
        $this->rme->layanan()->create(['id_item' => $lab->id_item, 'nama_layanan' => $lab->nama_item, 'jenis_layanan' => 'laboratorium',
            'qty' => 1, 'tarif' => 5000, 'kode_akun_pendapatan_snapshot' => '413']);
        $this->rx->items()->create(['id_item' => 'OBT039', 'nama_item_snapshot' => 'Paracetamol', 'qty' => 4, 'satuan_snapshot' => 'tablet']);
        $this->group = $this->rx->racikans()->create(['id_racikan' => 'A2-G', 'nama_racikan' => 'puyer meriang', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus', 'urutan' => 1]);
        foreach ([['OBT039', '125', '500', 'TABLET', '0.25'], ['OBT036', '0.5', '0.75', 'KAPLET', '0.666666666667']] as [$id,$dose,$strength,$unit,$qty]) {
            $this->group->ingredients()->create(['id_item' => $id, 'nama_item_snapshot' => Item::find($id)->nama_item, 'qty' => $qty,
                'satuan_snapshot' => $unit, 'dose_value' => $dose, 'dose_unit' => 'MG', 'strength_value_snapshot' => $strength,
                'strength_unit_snapshot' => 'MG', 'strength_denominator_snapshot' => $unit, 'urutan' => 1]);
        }
        $this->trx = TransaksiPenjualan::create(['id_transaksi' => 'A2-T', 'no_transaksi' => 'A2-T', 'id_kasir' => $cashier->id_kasir,
            'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid', 'subtotal' => 0, 'total' => 0]);
    }

    private function select()
    {
        return $this->post(route('kasir.pos.transaksi.create'), ['selected_transaksi_id' => $this->trx->id_transaksi, 'id_rme' => $this->rme->id_rme]);
    }

    private function state(): string
    {
        $tables = ['items', 'transaksi_penjualans', 'detail_transaksis', 'racikan_pos_groups', 'pembayarans', 'jurnal_entries', 'prescription_pickup_queues'];

        return json_encode(array_map(fn ($t) => DB::table($t)->get()->all(), $tables));
    }

    public function test_full_mixed_visit_is_complete_and_idempotent_with_exact_racikan_and_material_units(): void
    {
        $stock = Item::pluck('stok', 'id_item')->all();
        $this->select()->assertSessionHasNoErrors()->assertSessionMissing('pos_warning');
        $rows = $this->trx->detailTransaksis()->get();
        $this->assertCount(10, $rows);
        $this->assertSame(54700, $this->trx->fresh()->subtotal);
        $this->assertSame(3, $rows->where('racikan_component_type', 'ingredient')->firstWhere('id_item', 'OBT039')->qty);
        $this->assertSame(7, $rows->where('racikan_component_type', 'ingredient')->firstWhere('id_item', 'OBT036')->qty);
        $this->assertSame(10, $rows->firstWhere('racikan_component_type', 'packaging')->qty);
        $this->assertSame(1, $rows->where('racikan_component_type', 'fee')->count());
        foreach (['JSA001' => 'layanan', 'JSA002' => 'layanan'] as $id => $unit) {
            $this->assertSame($unit, $rows->firstWhere('id_item', $id)->satuan_snapshot);
            $this->assertSame($unit, Item::findOrFail($id)->sellingUnitCode());
        }
        $lab = Item::where('tipe_item', 'jasa')->where('kode_akun_pendapatan', '413')->firstOrFail();
        $this->assertSame($lab->sellingUnitCode(), $rows->firstWhere('id_item', $lab->id_item)->satuan_snapshot);
        $this->assertSame('tablet', $rows->whereNull('racikan_component_type')->firstWhere('id_item', 'OBT039')->satuan_snapshot);
        $this->assertSame('lembar', $rows->firstWhere('racikan_component_type', 'packaging')->satuan_snapshot);
        $this->assertSame('jasa', $rows->firstWhere('racikan_component_type', 'fee')->satuan_snapshot);
        foreach (['ITM001' => 'pcs', 'ITM004' => 'pasang'] as $id => $unit) {
            $line = $rows->firstWhere('id_item', $id);
            $this->assertSame($unit, strtolower($line->satuan_snapshot));
            $this->assertSame('automatic', $line->billing_resolution);
            $this->assertTrue($rows->contains('rme_layanan_id', $line->rmeLayananMaterial->rme_layanan_id));
        }
        $ids = $rows->modelKeys();
        $this->select()->assertSessionHasNoErrors();
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->assertDontSee('Sinkronkan layanan induk');
        $this->assertSame($ids, $this->trx->detailTransaksis()->get()->modelKeys());
        $this->assertSame($stock, Item::pluck('stok', 'id_item')->all());
    }

    public function test_final_transaction_unit_snapshot_does_not_follow_later_master_changes(): void
    {
        $this->select()->assertSessionHasNoErrors();
        $detail = $this->trx->detailTransaksis()->where('id_item', 'JSA002')->firstOrFail();
        $before = $detail->getAttributes();
        $this->trx->forceFill(['finalized_at' => now()])->save();

        $item = Item::findOrFail('JSA002');
        $unit = \App\Models\Satuan::where('kode', 'unit')->firstOrFail();
        $item->itemUnits()->update(['satuan_id' => $unit->id]);
        $item->update(['satuan' => 'unit']);

        $this->assertSame($before, $detail->fresh()->getAttributes());
    }

    public function test_multi_item_shortage_lists_all_demands_before_any_detail_insert_and_rolls_back_binding(): void
    {
        Item::find('OBT036')->update(['stok' => 3]);
        Item::find('ITM005')->update(['stok' => 6]);
        $before = $this->state();
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (str_starts_with(strtolower($q->sql), 'insert into "detail_transaksis"')) {
                $writes[] = $q->sql;
            }
        });
        $response = $this->select()->assertSessionHasErrors('transaksi');
        $message = session('errors')->first('transaksi');
        $this->assertStringContainsString('Stok tidak mencukupi untuk memproses kunjungan ini.', $message);
        $this->assertStringContainsString('dibutuhkan 7 KAPLET, tersedia 3 KAPLET', $message);
        $this->assertStringContainsString('dibutuhkan 10 LEMBAR, tersedia 6 LEMBAR', $message);
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->state());
        $this->assertNull($this->trx->fresh()->id_rme);
    }

    public function test_ordinary_and_racikan_same_item_are_aggregated_and_retry_after_restock_imports_once(): void
    {
        Item::find('OBT039')->update(['stok' => 6]); // ordinary 4 + rounded racikan 3
        $before = $this->state();
        $this->select()->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('dibutuhkan 7 TABLET, tersedia 6 TABLET', session('errors')->first('transaksi'));
        $this->assertSame($before, $this->state());
        Item::find('OBT039')->update(['stok' => 7]);
        $this->select()->assertSessionHasNoErrors();
        $this->select()->assertSessionHasNoErrors();
        $this->assertSame(7, $this->trx->detailTransaksis()->where('id_item', 'OBT039')->sum('qty'));
        $this->assertDatabaseCount('detail_transaksis', 10);
        $this->assertSame(7, Item::find('OBT039')->stok);
    }

    public function test_preflight_is_read_only_and_includes_existing_manual_stock_demand(): void
    {
        DetailTransaksi::create(['id_transaksi' => $this->trx->id_transaksi, 'id_item' => 'OBT039', 'source' => 'manual',
            'nama_item_snapshot' => 'Retail', 'qty' => 2, 'satuan_snapshot' => 'tablet', 'harga_satuan' => 100, 'subtotal' => 200, 'kode_akun_pendapatan' => '411']);
        Item::find('OBT039')->update(['stok' => 8]);
        $before = $this->state();
        try {
            DB::transaction(fn () => app(ClinicalVisitStockPreflight::class)->check($this->trx, $this->rme));
            $this->fail('Combined shortage was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('dibutuhkan 9 TABLET, tersedia 8 TABLET', $e->getMessage());
        }
        $this->assertSame($before, $this->state());
    }

    public function test_material_can_use_exact_physical_unit_when_default_box_is_not_divisible(): void
    {
        $item = Item::find('ITM001');
        $item->itemUnits()->update(['is_default' => false]);
        $box = \App\Models\Satuan::firstOrCreate(['kode' => 'box'], ['nama' => 'Box']);
        ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $box->id, 'factor_to_base' => 10, 'is_default' => true]);
        $item->update(['harga_default' => 10000]);
        $this->select()->assertSessionHasNoErrors();
        $line = $this->trx->detailTransaksis()->where('id_item', 'ITM001')->sole();
        $this->assertSame('pcs', strtolower($line->satuan_snapshot));
        $this->assertSame(1, $line->qty);
        $this->assertSame(1, $line->stock_factor_snapshot);
        $this->assertSame(1000, $line->harga_satuan);
        $this->assertSame('automatic', $line->billing_resolution);
    }

    public function test_incomplete_existing_draft_recovers_parent_before_material_and_racikan_in_one_transaction(): void
    {
        $this->trx->update(['id_rme' => $this->rme->id_rme, 'id_pasien' => $this->rme->id_pasien, 'id_dokter' => $this->rme->id_dokter]);
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->assertDontSee('Sinkronkan layanan induk');
        $this->assertDatabaseCount('detail_transaksis', 10);
    }

    public function test_incomplete_draft_recovery_shortage_leaves_no_service_or_material_fragments(): void
    {
        $this->trx->update(['id_rme' => $this->rme->id_rme, 'id_pasien' => $this->rme->id_pasien, 'id_dokter' => $this->rme->id_dokter]);
        Item::find('ITM005')->update(['stok' => 0]);
        $before = $this->state();
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->assertSee('Stok tidak mencukupi');
        $this->assertSame($before, $this->state());
    }

    public function test_downstream_fee_validation_failure_rolls_back_all_rows_after_preflight_passes(): void
    {
        Item::find('JSA010')->update(['harga_default' => 0]);
        $before = $this->state();
        $this->select()->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $this->state());
        $this->assertNull($this->trx->fresh()->id_rme);
        Item::find('JSA010')->update(['harga_default' => 1000]);
        $this->select()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('detail_transaksis', 10);
    }

    public function test_multiple_groups_aggregate_packaging_and_charge_one_fee(): void
    {
        $second = $this->group->replicate();
        $second->id_racikan = 'A2-G2';
        $second->save();
        foreach ($this->group->ingredients as $ingredient) {
            $copy = $ingredient->replicate();
            $copy->id_racikan = $second->id_racikan;
            $copy->save();
        }
        Item::find('ITM005')->update(['stok' => 19]);
        $before = $this->state();
        $this->select()->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('dibutuhkan 20 LEMBAR, tersedia 19 LEMBAR', session('errors')->first('transaksi'));
        $this->assertSame($before, $this->state());
        Item::find('ITM005')->update(['stok' => 20]);
        $this->select()->assertSessionHasNoErrors();
        $rows = $this->trx->detailTransaksis()->get();
        $this->assertSame(4, $rows->where('racikan_component_type', 'ingredient')->count());
        $this->assertSame(2, $rows->where('racikan_component_type', 'packaging')->count());
        $this->assertSame(1, $rows->where('racikan_component_type', 'fee')->count());
        $this->select()->assertSessionHasNoErrors();
        $this->assertSame($rows->modelKeys(), $this->trx->detailTransaksis()->get()->modelKeys());
    }

    public function test_second_draft_cannot_import_a_claimed_visit(): void
    {
        $this->select()->assertSessionHasNoErrors();
        $other = $this->trx->replicate(['id_rme', 'id_eresep', 'id_pasien', 'id_dokter']);
        $other->id_transaksi = 'A2-OTHER';
        $other->no_transaksi = 'A2-OTHER';
        $other->save();
        $before = $this->state();
        $this->post(route('kasir.pos.transaksi.create'), ['selected_transaksi_id' => $other->id_transaksi, 'id_rme' => $this->rme->id_rme])->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $this->state());
    }
}
