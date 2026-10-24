<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use App\Services\TransaksiPostingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualPosUnitSellingTest extends TestCase
{
    use RefreshDatabase;

    private TransaksiPenjualan $trx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('role', 'kasir')->sole());
        $this->trx = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-UNIT', 'no_transaksi' => 'TRX-UNIT', 'id_kasir' => Kasir::sole()->id_kasir,
            'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid',
            'subtotal' => 0, 'total' => 0, 'diskon' => 0,
        ]);
    }

    private function add(string $id = 'OBT023'): DetailTransaksi
    {
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => $id])->assertSessionHasNoErrors();

        return $this->trx->detailTransaksis()->where('id_item', $id)->latest('id_detail')->firstOrFail();
    }

    private function switch(DetailTransaksi $row, string $unit)
    {
        return $this->post(route('kasir.pos.items.unit', [$this->trx->id_transaksi, $row->id_detail]), ['satuan' => $unit]);
    }

    public function test_only_the_thirteen_approved_exact_mappings_are_eligible(): void
    {
        $cart = app(PosCartService::class);
        $actual = Item::all()->filter(fn ($item) => $cart->manualUnitOptions($item))->pluck('id_item')->sort()->values()->all();
        $this->assertSame(['OBT004', 'OBT009', 'OBT010', 'OBT011', 'OBT015', 'OBT017', 'OBT019', 'OBT020', 'OBT023', 'OBT025', 'OBT027', 'OBT032', 'OBT037'], $actual);
        $this->assertSame(['kaplet' => 1, 'strip' => 10], $cart->manualUnitOptions(Item::findOrFail('OBT023')));
        $this->assertSame(['tablet' => 1, 'strip' => 15], $cart->manualUnitOptions(Item::findOrFail('OBT009')));
        $this->assertSame(['tablet' => 1, 'blister' => 10], $cart->manualUnitOptions(Item::findOrFail('OBT010')));
        $item = Item::findOrFail('OBT023');
        $item->itemUnits()->where('factor_to_base', 10)->update(['factor_to_base' => 12]);
        $this->assertSame([], $cart->manualUnitOptions($item));
    }

    public function test_prices_snapshots_quantity_and_totals_follow_selected_item_unit(): void
    {
        $row = $this->add();
        $this->assertSame(7937, $row->harga_satuan);
        $this->assertSame(10, $row->stock_factor_snapshot);
        $this->switch($row, 'kaplet')->assertSessionHasNoErrors();
        $this->assertSame(['kaplet', 1, 794, 1], [$row->refresh()->satuan_snapshot, $row->stock_factor_snapshot, $row->harga_satuan, $row->qty]);
        $this->post(route('kasir.pos.items.qty', [$this->trx->id_transaksi, $row->id_detail]), ['qty' => 2])->assertSessionHasNoErrors();
        $this->assertSame(1588, $row->refresh()->subtotal);
        $this->assertSame(1588, $this->trx->refresh()->total);
        $this->switch($row, 'strip')->assertSessionHasNoErrors();
        $this->assertSame([2, 7937, 15874, 10], [$row->refresh()->qty, $row->harga_satuan, $row->subtotal, $row->stock_factor_snapshot]);
        $ardium = $this->add('OBT009');
        $this->switch($ardium, 'tablet')->assertSessionHasNoErrors();
        $this->assertSame(15306, $ardium->refresh()->harga_satuan);
    }

    public function test_same_unit_merges_but_mixed_units_remain_separate_and_stock_is_aggregated(): void
    {
        $kaplet = $this->add();
        $this->switch($kaplet, 'kaplet')->assertSessionHasNoErrors();
        $this->post(route('kasir.pos.items.qty', [$this->trx->id_transaksi, $kaplet->id_detail]), ['qty' => 2])->assertSessionHasNoErrors();
        $strip = $this->add();
        $this->assertNotSame($kaplet->id_detail, $strip->id_detail);
        $this->add();
        $this->assertSame(2, $strip->refresh()->qty);
        $this->assertSame(2, $this->trx->detailTransaksis()->count());
        Item::findOrFail('OBT023')->update(['stok' => 22]);
        $this->post(route('kasir.pos.items.qty', [$this->trx->id_transaksi, $kaplet->id_detail]), ['qty' => 3])->assertSessionHasErrors('items');
        $this->assertSame(2, $kaplet->refresh()->qty);
        $this->switch($kaplet, 'strip')->assertSessionHasErrors('items');
        app(TransaksiPostingService::class)->finalize($this->trx->refresh());
        $this->assertSame(0, Item::findOrFail('OBT023')->stok);
    }

    public function test_manual_stock_snapshot_survives_master_changes_and_legacy_null_falls_back(): void
    {
        $row = $this->add();
        $item = Item::findOrFail('OBT023');
        $item->itemUnits()->where('factor_to_base', 10)->update(['factor_to_base' => 12]);
        $cart = app(PosCartService::class);
        $this->assertSame(10, $cart->stockBaseQty($row, $item));
        $row->stock_factor_snapshot = null;
        $this->assertSame(12, $cart->stockBaseQty($row, $item));
    }

    public function test_protected_sources_cannot_switch_and_manual_add_does_not_merge_with_prescription(): void
    {
        $row = $this->add();
        $row->update(['source' => 'eresep']);
        $this->switch($row, 'kaplet')->assertSessionHasErrors('items');
        $manual = $this->add();
        $this->assertNotSame($row->id_detail, $manual->id_detail);
        $this->assertSame(1, $row->refresh()->qty);
        $manual->update(['racikan_component_type' => 'ingredient']);
        $this->switch($manual, 'kaplet')->assertSessionHasErrors('items');
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => 'JSA002'])->assertSessionHasErrors('items');
        foreach (['OBT008', 'OBT022', 'OBT034', 'OBT026', 'OBT029', 'ITM002'] as $id) {
            $other = $this->add($id);
            $this->switch($other, 'strip')->assertSessionHasErrors('items');
        }
    }

    public function test_forged_unit_and_locked_transaction_are_rejected(): void
    {
        $row = $this->add();
        foreach (['tablet', 'pcs', '999', 'ml'] as $unit) {
            $this->switch($row, $unit)->assertSessionHasErrors('items');
        }
        $this->assertSame('strip', $row->refresh()->satuan_snapshot);
        $this->trx->forceFill(['finalized_at' => now()])->save();
        $this->switch($row, 'kaplet')->assertStatus(409);
    }

    public function test_changed_master_configuration_rejects_switching_and_preserves_existing_row(): void
    {
        $row = $this->add();
        $this->switch($row, 'kaplet')->assertSessionHasNoErrors();
        Item::findOrFail('OBT023')->itemUnits()->where('factor_to_base', 10)->update(['factor_to_base' => 12]);
        $before = $row->refresh()->toArray();
        $this->switch($row, 'strip')->assertSessionHasErrors('items');
        $this->post(route('kasir.pos.items.qty', [$this->trx->id_transaksi, $row->id_detail]), ['qty' => 2])->assertSessionHasErrors('items');
        $this->assertSame($before, $row->refresh()->toArray());
    }

    public function test_readding_default_unit_cannot_reinterpret_a_frozen_factor_after_master_change(): void
    {
        $row = $this->add();
        Item::findOrFail('OBT023')->itemUnits()->where('factor_to_base', 10)->update(['factor_to_base' => 12]);
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => 'OBT023'])->assertSessionHasErrors('items');
        $this->assertSame(1, $row->refresh()->qty);
        $this->assertSame(10, $row->stock_factor_snapshot);
        $this->assertSame(1, $this->trx->detailTransaksis()->count());
    }

    public function test_two_base_units_deduct_two_and_not_two_default_packages(): void
    {
        $row = $this->add();
        $this->switch($row, 'kaplet')->assertSessionHasNoErrors();
        $this->post(route('kasir.pos.items.qty', [$this->trx->id_transaksi, $row->id_detail]), ['qty' => 2])->assertSessionHasNoErrors();
        app(TransaksiPostingService::class)->finalize($this->trx->refresh());
        $this->assertSame(998, Item::findOrFail('OBT023')->stok);
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->assertDontSee('data-manual-unit-select', false);
    }

    public function test_generated_provenance_never_qualifies_even_for_an_approved_item(): void
    {
        $row = $this->add();
        $cart = app(PosCartService::class);
        foreach (['eresep_item_id', 'rme_layanan_id', 'rme_layanan_material_id', 'e_resep_racikan_id', 'e_resep_racikan_ingredient_id', 'racikan_component_type'] as $field) {
            $protected = clone $row;
            $protected->$field = $field === 'racikan_component_type' ? 'packaging' : 1;
            $this->assertFalse($cart->isManualOrdinary($protected));
            try {
                $cart->manualUnitInfo($protected, Item::findOrFail('OBT023'), 'kaplet');
                $this->fail('Generated/provenance-linked line accepted.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Satuan penjualan item tidak diizinkan.', $exception->getMessage());
            }
        }
    }

    public function test_invoice_history_and_cash_posting_use_selected_snapshots_and_monetary_total(): void
    {
        $row = $this->add();
        $this->switch($row, 'kaplet')->assertSessionHasNoErrors();
        foreach (['kasir.transaksi.invoice', 'kasir.riwayat.show'] as $route) {
            $this->get(route($route, $this->trx->id_transaksi))->assertOk()->assertSee('kaplet')->assertSee('794');
        }
        $this->trx->update(['id_pasien' => 'PSN001']);
        app(\App\Services\PaymentService::class)->payCash($this->trx->id_transaksi, 1000);
        $this->assertSame(794, \App\Models\Pembayaran::sole()->gross_amount);
        $journal = \App\Models\JurnalEntry::where('ref_type', 'payment')->get();
        $this->assertNotEmpty($journal);
        $this->assertEquals($journal->where('posisi_dr_cr', 'D')->sum('nominal'), $journal->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertEquals(794, $journal->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(999, Item::findOrFail('OBT023')->stok);
    }

    public function test_selector_is_only_rendered_for_editable_manual_approved_rows(): void
    {
        $row = $this->add();
        $this->add('OBT008');
        $html = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-manual-unit-select'));
        $this->assertStringContainsString('value="kaplet"', $html);
        $this->assertStringContainsString('value="strip"', $html);
        $row->update(['source' => 'eresep']);
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->assertDontSee('data-manual-unit-select', false);
    }
}
