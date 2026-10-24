<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\JurnalEntry;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\PrescriptionPickupQueue;
use App\Models\RacikanPosGroup;
use App\Models\Rme;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use App\Services\Kasir\RacikanIngredientImportService;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use App\Services\TransactionTotalService;
use App\Services\TransaksiPostingService;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RacikanPosIngredientImportTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    private TransaksiPenjualan $trx;

    private EResep $prescription;

    private EResepRacikan $group;

    private EResepRacikanIngredient $ingredient;

    private Item $item;

    private ItemUnit $tablet;

    private Kasir $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas / Bank', '411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi',
            '414' => 'Potongan Penjualan', '213' => 'PPN Keluaran', '212' => 'Utang Jasa Dokter',
            '511' => 'Beban Komisi Dokter', '113' => 'Dana QRIS dalam Settlement'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => (string) $code], ['nama_akun' => $name]);
        }
        $this->seed(RacikanPosMasterSeeder::class);
        Item::findOrFail('JSA010')->update(['harga_default' => 1000]);
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active', 'email_verified_at' => now()]);
        $this->cashier = Kasir::create(['id_kasir' => 'KS-R2', 'user_id' => $user->id, 'shift_jaga' => 1]);
        $this->actingAs($user);
        $patient = $this->patient('PS-R2');
        $this->trx = $this->transaction('TRX-R2');
        $this->prescription = EResep::create(['id_eresep' => 'ER-R2', 'id_pasien' => $patient->id_pasien, 'tgl_eresep' => today()]);
        $this->prescription->forceFill(['status_eresep' => 'final', 'source' => 'external'])->save();
        $this->item = $this->item('OB-R2');
        $this->tablet = $this->unit($this->item, 'tablet', 1, true);
        $this->group = EResepRacikan::create(['id_racikan' => 'RAC-R2', 'id_eresep' => 'ER-R2',
            'nama_racikan' => 'Puyer Demam', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'kapsul',
            'aturan_pakai' => '3 kali sehari', 'urutan' => 1]);
        $this->ingredient = $this->ingredient();
        // These ingredient regressions use an explicit no-packaging fixture;
        // packaging decisions are exercised through production routes in R3 tests.
        RacikanPosGroup::create(['id_transaksi' => 'TRX-R2', 'e_resep_racikan_id' => 'RAC-R2',
            'packaging_required' => false, 'packaging_resolved_at' => now()]);
    }

    public function test_final_ingredient_import_persists_exact_provenance_and_snapshots(): void
    {
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertOk()->assertJson(['added' => 1, 'resolved' => true]);
        $detail = $this->detail();
        $this->assertSame($this->ingredient->id, $detail->e_resep_racikan_ingredient_id);
        $this->assertSame('ingredient', $detail->racikan_component_type);
        $this->assertSame('eresep', $detail->source);
        $this->assertNull($detail->eresep_item_id);
        $this->assertNull($detail->e_resep_racikan_id);
        $this->assertSame('Clinical medicine', $detail->nama_item_snapshot);
        $this->assertSame('tablet', $detail->satuan_snapshot);
        $this->assertSame(5, $detail->qty);
        $this->assertSame(1000, $detail->harga_satuan);
        $this->assertSame(5000, $detail->subtotal);
        $this->assertSame('411', $detail->kode_akun_pendapatan);
        $this->assertSame(1, $detail->stock_factor_snapshot);
        $this->assertSame('obat', $detail->item_type_snapshot);
        $this->assertSame('automatic', $detail->billing_resolution);
        $this->assertNotNull($this->trx->refresh()->racikan_pos_resolved_at);
        $this->assertSame('PS-R2', $this->trx->id_pasien);
        $this->assertSame(1000, $this->item->refresh()->stok);
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_draft_prescription_is_rejected_without_mutations(): void
    {
        $this->prescription->forceFill(['status_eresep' => 'draft'])->save();
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNull($this->trx->refresh()->id_eresep);
    }

    #[DataProvider('batchQuantities')]
    public function test_rounding_happens_after_decimal_safe_batch_multiplication(string $perOutput, string $output, int $expected): void
    {
        $this->ingredient->update(['qty' => $perOutput]);
        $this->group->update(['qty_hasil' => $output]);
        $this->import();
        $this->assertSame($expected, $this->detail()->qty);
    }

    public static function batchQuantities(): array
    {
        return ['half times ten' => ['0.5', '10', 5], 'fractional batch' => ['1.5', '3', 5],
            'exact decimal' => ['0.1', '10', 1], 'smallest decimal fraction' => ['0.001', '0.001', 1],
            'just over one' => ['0.333', '3.004', 2], 'whole batch' => ['1', '10', 10]];
    }

    public function test_clinical_records_are_unchanged_by_automatic_and_manual_import(): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg', 'qty' => '250']);
        $beforeIngredient = $this->ingredient->refresh()->getAttributes();
        $beforeGroup = $this->group->refresh()->getAttributes();
        $beforePrescription = $this->prescription->refresh()->getAttributes();
        $this->import();
        $this->import([$this->ingredient->id => ['item_unit_id' => $this->tablet->id, 'qty' => 3]]);
        $this->assertSame($beforeIngredient, $this->ingredient->refresh()->getAttributes());
        $this->assertSame($beforeGroup, $this->group->refresh()->getAttributes());
        $this->assertSame($beforePrescription, $this->prescription->refresh()->getAttributes());
    }

    public function test_known_item_unit_path_bills_base_ml_instead_of_bottle(): void
    {
        $this->tablet->delete();
        $this->unit($this->item, 'mL', 1, false);
        $this->unit($this->item, 'bottle', 60, true);
        $this->ingredient->update(['qty' => '0.5', 'satuan_snapshot' => ' ML ']);
        $this->import();
        $detail = $this->detail();
        $this->assertSame(5, $detail->qty);
        $this->assertSame('ml', $detail->satuan_snapshot);
        $this->assertSame(1, $detail->stock_factor_snapshot);
        $this->assertSame(17, $detail->harga_satuan);
    }

    public function test_multi_level_packaging_still_bills_base_unit(): void
    {
        $this->tablet->update(['is_default' => false]);
        $this->unit($this->item, 'strip', 10, false);
        $this->unit($this->item, 'box', 100, true);
        $this->ingredient->update(['qty' => '15', 'satuan_snapshot' => 'tablet']);
        $this->import();
        $this->assertSame(150, $this->detail()->qty);
        $this->assertSame('tablet', $this->detail()->satuan_snapshot);
        $this->assertSame(1, $this->detail()->stock_factor_snapshot);
        $this->assertSame(10, $this->detail()->harga_satuan);
    }

    #[DataProvider('unsafeUnits')]
    public function test_unproven_units_do_not_guess(string $clinical, string $selling): void
    {
        $this->tablet->delete();
        $this->unit($this->item, $selling, 1, true);
        $this->ingredient->update(['qty' => '250', 'satuan_snapshot' => $clinical]);
        $result = $this->import();
        $this->assertSame([$this->ingredient->id], $result['unresolved']);
        $this->assertFalse($result['resolved']);
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNull($this->trx->refresh()->racikan_pos_resolved_at);
    }

    public static function unsafeUnits(): array
    {
        return ['mg without strength' => ['mg', 'tablet'], 'ml without volume' => ['mL', 'bottle'],
            'free text' => ['sendok kecil', 'tablet'], 'missing unit' => ['', 'tablet']];
    }

    public function test_legacy_item_same_unit_can_resolve_without_inventing_metadata(): void
    {
        $this->tablet->delete();
        $this->import();
        $this->assertSame(5, $this->detail()->qty);
        $this->assertSame(1, $this->detail()->stock_factor_snapshot);
    }

    public function test_ambiguous_default_requires_configuration_instead_of_arbitrary_selection(): void
    {
        $this->unit($this->item, 'strip', 10, true);
        $this->assertFalse($this->import()['resolved']);
        $this->postJson($this->url(), $this->manualPayload($this->tablet->id, 1))->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_invalid_stock_factor_requires_configuration(): void
    {
        $this->tablet->update(['factor_to_base' => 0]);
        $this->assertFalse($this->import()['resolved']);
        $this->postJson($this->url(), $this->manualPayload($this->tablet->id, 1))->assertUnprocessable();
    }

    public function test_manual_resolution_accepts_owned_unit_and_whole_quantity(): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg', 'qty' => 250]);
        $this->import();
        $this->postJson($this->url(), $this->manualPayload($this->tablet->id, 4))->assertOk()->assertJson(['resolved' => true]);
        $detail = $this->detail();
        $this->assertSame(4, $detail->qty);
        $this->assertSame('manual', $detail->billing_resolution);
        $this->assertSame(1, $detail->stock_factor_snapshot);
        $this->assertSame('obat', $detail->item_type_snapshot);
        $this->assertSame($this->item->id_item, $detail->id_item);
        $this->assertSame($this->ingredient->id, $detail->e_resep_racikan_ingredient_id);
    }

    public function test_manual_resolution_rejects_foreign_item_unit(): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        $foreign = $this->unit($this->item('OTHER'), 'tablet', 1, true);
        $this->postJson($this->url(), $this->manualPayload($foreign->id, 1))->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNull($this->trx->refresh()->id_eresep);
    }

    #[DataProvider('invalidQuantities')]
    public function test_manual_resolution_rejects_invalid_quantity_at_route_and_service(mixed $qty): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        $this->postJson($this->url(), $this->manualPayload($this->tablet->id, $qty))->assertUnprocessable();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->import([$this->ingredient->id => ['item_unit_id' => $this->tablet->id, 'qty' => $qty]]);
    }

    public static function invalidQuantities(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'fraction' => [1.5], 'fraction string' => ['1.5'],
            'missing' => [null], 'oversized' => ['2147483648']];
    }

    public function test_manual_resolution_rejects_ingredient_outside_selected_prescription(): void
    {
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2',
            'manual' => [999999 => ['item_unit_id' => $this->tablet->id, 'qty' => 1]]])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_manual_resolution_cannot_change_item_identity(): void
    {
        $payload = $this->manualPayload($this->tablet->id, 1);
        $payload['manual'][$this->ingredient->id]['id_item'] = 'OTHER';
        $this->postJson($this->url(), $payload)->assertUnprocessable();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->import($payload['manual']);
    }

    public function test_retry_preserves_existing_detail_and_price_snapshots(): void
    {
        $this->import();
        $before = $this->detail()->getAttributes();
        $marker = $this->trx->refresh()->racikan_pos_resolved_at->toDateTimeString();
        $this->item->update(['harga_default' => 9999, 'nama_item' => 'Changed medicine']);
        $this->tablet->update(['factor_to_base' => 10]);
        $this->travel(5)->minutes();
        $this->assertSame(0, $this->import()['added']);
        $this->assertSame($before, $this->detail()->getAttributes());
        $this->assertSame($marker, $this->trx->refresh()->racikan_pos_resolved_at->toDateTimeString());
    }

    public function test_partially_imported_source_is_reused_when_manual_resolution_completes_batch(): void
    {
        $unsafe = $this->ingredient(['satuan_snapshot' => 'mg']);
        $result = $this->import();
        $this->assertSame(1, $result['added']);
        $this->assertSame([$unsafe->id], $result['unresolved']);
        $before = $this->detail()->getAttributes();
        $this->assertNull($this->trx->refresh()->racikan_pos_resolved_at);
        $this->assertSame(1, $this->import([$unsafe->id => ['item_unit_id' => $this->tablet->id, 'qty' => 1]])['added']);
        $this->assertSame($before, $this->detail()->getAttributes());
        $this->assertSame(2, $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->count());
        $this->assertNotNull($this->trx->refresh()->racikan_pos_resolved_at);
    }

    public function test_same_item_from_two_groups_remains_two_distinct_rows(): void
    {
        $second = EResepRacikan::create(['id_racikan' => 'RAC-B', 'id_eresep' => 'ER-R2',
            'nama_racikan' => 'Puyer Kedua', 'qty_hasil' => 3, 'satuan_hasil_snapshot' => 'kapsul', 'urutan' => 2]);
        $other = $this->ingredient(['id_racikan' => $second->id_racikan, 'qty' => '1.5']);
        $this->import();
        $details = $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->get();
        $this->assertCount(2, $details);
        $this->assertSame([$this->ingredient->id, $other->id], $details->pluck('e_resep_racikan_ingredient_id')->all());
        $this->assertSame([5, 5], $details->pluck('qty')->all());
    }

    public function test_mixed_ordinary_and_racikan_preserve_distinct_sources_for_same_item(): void
    {
        $ordinary = EResepItem::create(['id_eresep' => 'ER-R2', 'id_item' => $this->item->id_item,
            'satuan_snapshot' => 'tablet', 'qty' => 2]);
        app(PosCartService::class)->attachEresep($this->trx, 'ER-R2', [$ordinary->id]);
        $ordinaryDetail = $this->trx->detailTransaksis()->sole();
        $before = $ordinaryDetail->getAttributes();
        $this->import();
        $this->assertSame($before, $ordinaryDetail->refresh()->getAttributes());
        $this->assertSame(3, $this->trx->detailTransaksis()->count());
        $this->assertSame(5, $this->detail()->qty);
        $this->assertSame(8000, $this->trx->refresh()->total);
    }

    public function test_racikan_import_does_not_claim_ordinary_import_marker_early(): void
    {
        EResepItem::create(['id_eresep' => 'ER-R2', 'id_item' => $this->item->id_item, 'qty' => 2]);
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->assertNull($this->trx->refresh()->id_eresep);
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_manual_add_never_merges_into_racikan_row_before_or_after_import(): void
    {
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => $this->item->id_item])->assertRedirect();
        $manual = $this->trx->detailTransaksis()->sole();
        $this->import();
        $racikanBefore = $this->detail()->getAttributes();
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => $this->item->id_item])->assertRedirect();
        $this->assertSame($racikanBefore, $this->detail()->getAttributes());
        $this->assertSame(2, $manual->refresh()->qty);
        $this->assertSame(3, $this->trx->detailTransaksis()->count());
    }

    public function test_item_add_with_only_racikan_row_creates_separate_manual_row(): void
    {
        $this->import();
        $before = $this->detail()->getAttributes();
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => $this->item->id_item])->assertRedirect();
        $this->assertSame($before, $this->detail()->getAttributes());
        $this->assertSame(1, $this->trx->detailTransaksis()->where('source', 'manual')->sole()->qty);
    }

    public function test_generic_quantity_and_unit_edits_reject_racikan_rows(): void
    {
        $this->import();
        $detail = $this->detail();
        $before = $detail->getAttributes();
        $this->post(route('kasir.pos.items.qty', [$this->trx->id_transaksi, $detail->id_detail]), ['qty' => 1])
            ->assertSessionHasErrors('items');
        $this->post(route('kasir.pos.items.unit', [$this->trx->id_transaksi, $detail->id_detail]), ['satuan' => 'tablet'])
            ->assertSessionHasErrors('items');
        $this->assertSame($before, $detail->refresh()->getAttributes());
    }

    public function test_resolved_retry_preserves_intentional_group_removal(): void
    {
        $this->import();
        $this->post(route('kasir.pos.racikan.remove', [$this->trx->id_transaksi, $this->group->id_racikan]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $this->import()['added']);
        $this->assertSame(0, $this->trx->detailTransaksis()->whereNotNull('racikan_component_type')->count());
        $this->assertTrue($this->trx->racikanPosGroups()->sole()->is_removed);
        $this->assertNotNull($this->trx->fresh()->racikan_pos_resolved_at);
    }

    public function test_missing_nonremoved_automatic_ingredient_self_repairs(): void
    {
        $this->import();
        $detail = $this->detail();
        $detail->delete();

        $result = $this->import();

        $this->assertSame(1, $result['added']);
        $this->assertNotSame($detail->id_detail, $this->detail()->id_detail);
        $this->assertFalse($this->trx->racikanPosGroups()->sole()->is_removed);
        $this->assertNotNull($this->trx->fresh()->racikan_pos_resolved_at);
    }

    #[DataProvider('finalizedStates')]
    public function test_finalized_cart_rejects_import_and_manual_resolution(string $status): void
    {
        $this->import();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->trx->refresh()->update(['status_pembayaran' => $status]);
        $before = $this->detail()->getAttributes();
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertConflict();
        $this->postJson($this->url(), $this->manualPayload($this->tablet->id, 1))->assertConflict();
        $this->assertSame($before, $this->detail()->getAttributes());
        $this->assertSame(995, $this->item->refresh()->stok);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $this->expectException(RuntimeException::class);
        $this->import();
    }

    public static function finalizedStates(): array
    {
        return ['unpaid' => ['unpaid'], 'pending' => ['pending'], 'paid' => ['paid']];
    }

    public function test_snapshot_drives_stock_after_master_factor_change_and_finalization_is_idempotent(): void
    {
        $this->tablet->update(['is_default' => false]);
        $strip = $this->unit($this->item, 'strip', 10, true);
        $this->import();
        $this->assertSame(5, $this->detail()->qty);
        $this->assertSame(1, $this->detail()->stock_factor_snapshot);
        $this->tablet->update(['factor_to_base' => 2]);
        $strip->update(['factor_to_base' => 20]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(995, $this->item->refresh()->stok);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_ordinary_stock_conversion_still_uses_existing_master_lookup(): void
    {
        $this->tablet->update(['is_default' => false]);
        $strip = $this->unit($this->item, 'strip', 10, true);
        $ordinary = EResepItem::create(['id_eresep' => 'ER-R2', 'id_item' => $this->item->id_item,
            'satuan_snapshot' => 'strip', 'qty' => 1]);
        app(PosCartService::class)->attachEresep($this->trx, 'ER-R2', [$ordinary->id]);
        $this->trx->racikanPosGroups()->delete();
        $strip->update(['factor_to_base' => 20]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(980, $this->item->refresh()->stok);
        $this->assertNull($this->trx->detailTransaksis()->sole()->stock_factor_snapshot);
    }

    public function test_manual_price_matches_existing_selected_unit_price_and_discount_totals(): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        $this->tablet->update(['is_default' => false]);
        $strip = $this->unit($this->item, 'strip', 10, true);
        $this->item->update(['harga_default' => 10000]);
        $this->trx->update(['diskon' => 10]);
        $expected = app(PosCartService::class)->resolveUnitInfo($this->item->fresh(), 'tablet');
        $this->import([$this->ingredient->id => ['item_unit_id' => $this->tablet->id, 'qty' => 5]]);
        $this->assertSame($expected['unit_price'], $this->detail()->harga_satuan);
        $this->assertSame(6000, $this->trx->refresh()->subtotal);
        $this->assertSame(5400, $this->trx->total);
        $this->assertSame(0, app(TransactionTotalService::class)->calculate($this->trx)['ppn']);
        $this->assertSame(10, $strip->factor_to_base);
    }

    public function test_racikan_payment_keeps_cash_basis_discount_journal_and_existing_queue_qualification(): void
    {
        $this->trx->update(['diskon' => 10]);
        $this->import();
        $this->assertDatabaseCount('jurnal_entries', 0);
        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(5400, (int) $payment->gross_amount);
        $this->assertSame(5000, (int) $entries->firstWhere('kode_akun', '411')->nominal);
        $this->assertSame('K', $entries->firstWhere('kode_akun', '411')->posisi_dr_cr);
        $this->assertSame(600, (int) $entries->firstWhere('kode_akun', '414')->nominal);
        $this->assertSame('D', $entries->firstWhere('kode_akun', '414')->posisi_dr_cr);
        $this->assertSame(6000, (int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(6000, (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertCount(4, $entries);
        $this->assertSame(995, $this->item->refresh()->stok);
        $this->assertSame(1, PrescriptionPickupQueue::count());
    }

    public function test_successful_qris_webhook_keeps_discount_accounting_stock_and_retry_semantics(): void
    {
        \App\Models\Setting::set('qris_mdr_free_threshold', '0');
        $this->trx->update(['diskon' => 10]);
        $this->import();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $payment = Pembayaran::create(['id_pembayaran' => 'PAY-R2-QRIS', 'id_transaksi' => $this->trx->id_transaksi,
            'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 5400,
            'net_amount' => 5400, 'order_id' => 'ORDER-R2-QRIS']);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $payload = ['order_id' => 'ORDER-R2-QRIS', 'transaction_status' => 'settlement',
            'gross_amount' => '5400', 'transaction_id' => 'MID-R2-QRIS', 'settlement_time' => '2026-10-06 12:00:00'];
        app(MidtransWebhookService::class)->handle($payload);
        app(MidtransWebhookService::class)->handle($payload);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(5000, (int) $entries->firstWhere('kode_akun', '411')->nominal);
        $this->assertSame('K', $entries->firstWhere('kode_akun', '411')->posisi_dr_cr);
        $this->assertSame(600, (int) $entries->firstWhere('kode_akun', '414')->nominal);
        $this->assertSame('D', $entries->firstWhere('kode_akun', '414')->posisi_dr_cr);
        $this->assertSame(5362, (int) $entries->firstWhere('kode_akun', '113')->nominal);
        $this->assertSame(38, (int) $entries->firstWhere('kode_akun', '521')->nominal);
        $this->assertSame('D', $entries->firstWhere('kode_akun', '521')->posisi_dr_cr);
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertCount(5, $entries);
        $this->assertSame('paid', $this->trx->refresh()->status_pembayaran);
        $this->assertSame(995, $this->item->refresh()->stok);
        $this->assertSame(1, PrescriptionPickupQueue::count());
    }

    public function test_stale_transaction_object_cannot_manually_resolve_after_finalization(): void
    {
        $this->import();
        $stale = $this->trx->fresh();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertNull($stale->finalized_at);
        $this->expectException(RuntimeException::class);
        app(RacikanIngredientImportService::class)->import($stale, 'ER-R2',
            [$this->ingredient->id => ['item_unit_id' => $this->tablet->id, 'qty' => 1]]);
    }

    public function test_partial_batch_cannot_initiate_qris_before_resolution(): void
    {
        $this->ingredient(['satuan_snapshot' => 'mg']);
        $this->import();
        $this->expectException(RuntimeException::class);
        app(PaymentService::class)->payQris($this->trx->id_transaksi);
    }

    public function test_identity_mismatch_rejects_patient_without_partial_import(): void
    {
        $patient = $this->patient('PS-OTHER');
        $this->trx->update(['id_pasien' => $patient->id_pasien]);
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNull($this->trx->refresh()->id_eresep);
    }

    public function test_identity_mismatch_rejects_other_attached_prescription(): void
    {
        EResep::create(['id_eresep' => 'ER-OTHER']);
        $this->trx->update(['id_eresep' => 'ER-OTHER']);
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_identity_mismatch_rejects_other_rme(): void
    {
        $this->clinicalPrescription();
        Rme::create(['id_rme' => 'RME-OTHER', 'id_pasien' => 'PS-R2', 'id_dokter' => 'DR-R2', 'tgl_kunjungan' => today()]);
        $this->trx->update(['id_rme' => 'RME-OTHER']);
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_internal_prescription_inherits_valid_rme_patient_and_doctor_identity(): void
    {
        $this->clinicalPrescription();
        $this->import();
        $this->assertSame('RME-R2', $this->trx->refresh()->id_rme);
        $this->assertSame('DR-R2', $this->trx->id_dokter);
        $this->assertSame('PS-R2', $this->trx->id_pasien);
    }

    public function test_same_ingredient_cannot_be_imported_into_another_transaction(): void
    {
        $this->import();
        $other = $this->transaction('TRX-OTHER');
        try {
            app(RacikanIngredientImportService::class)->import($other, 'ER-R2');
            $this->fail('Duplicate clinical import accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('transaksi lain', $exception->getMessage());
        }
        $this->assertSame(1, DetailTransaksi::where('e_resep_racikan_ingredient_id', $this->ingredient->id)->count());
    }

    public function test_insufficient_combined_stock_rolls_back_all_imported_rows_and_marker(): void
    {
        $this->ingredient();
        $this->item->update(['stok' => 9]);
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNull($this->trx->refresh()->racikan_pos_resolved_at);
        $this->assertNull($this->trx->id_eresep);
        $this->assertSame(9, $this->item->refresh()->stok);
    }

    public function test_manual_item_add_checks_combined_stock_without_touching_racikan(): void
    {
        $this->import();
        $this->item->update(['stok' => 5]);
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => $this->item->id_item])
            ->assertSessionHasErrors('items');
        $this->assertSame(2, $this->trx->detailTransaksis()->count());
        $this->assertSame(5, $this->detail()->qty);
    }

    public function test_partial_racikan_cannot_finalize_or_take_payment(): void
    {
        $this->ingredient(['satuan_snapshot' => 'mg']);
        $this->import();
        $this->postJson(route('kasir.transaksi.finalize', $this->trx->id_transaksi))->assertUnprocessable();
        $this->assertNull($this->trx->refresh()->finalized_at);
        $this->assertSame(1000, $this->item->refresh()->stok);
        $this->expectException(RuntimeException::class);
        app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
    }

    public function test_failed_finalization_rolls_back_without_changing_snapshots(): void
    {
        $this->import();
        $before = $this->detail()->getAttributes();
        $this->item->update(['stok' => 4]);
        $this->postJson(route('kasir.transaksi.finalize', $this->trx->id_transaksi))->assertUnprocessable();
        $this->assertNull($this->trx->refresh()->finalized_at);
        $this->assertSame(4, $this->item->refresh()->stok);
        $this->assertSame($before, $this->detail()->getAttributes());
    }

    public function test_inactive_or_nonmedicine_item_is_not_imported(): void
    {
        $this->item->update(['is_active' => false]);
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->item->update(['is_active' => true, 'tipe_item' => 'lainnya']);
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_opening_linked_cart_automatically_adds_normal_racikan_rows_idempotently(): void
    {
        $this->trx->update(['id_eresep' => 'ER-R2', 'id_pasien' => 'PS-R2']);
        $url = route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]);
        $response = $this->get($url)->assertOk()->assertSee('RACIKAN: Puyer Demam')
            ->assertSee('data-racikan-component="ingredient"', false)->assertSee('data-racikan-component="fee"', false);
        foreach (['Impor bahan', 'Tagihan otomatis tersedia', 'Bahan belum diimpor', 'Total klinis:', 'Resolusi bahan racikan selesai.'] as $text) {
            $response->assertDontSee($text);
        }
        $before = $this->detail()->getAttributes();
        $total = $this->trx->refresh()->total;
        $this->get($url)->assertOk();
        $this->assertSame($before, $this->detail()->getAttributes());
        $this->assertSame(5, $this->detail()->qty);
        $this->assertSame('automatic', $this->detail()->billing_resolution);
        $this->assertSame($total, $this->trx->refresh()->total);
        $this->assertSame(6000, $total);
        $this->assertDatabaseCount('detail_transaksis', 2);
        $this->assertDatabaseCount('transaksi_penjualans', 1);
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_manually_resolved_exception_becomes_a_normal_cart_row(): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        $this->trx->update(['id_eresep' => 'ER-R2', 'id_pasien' => 'PS-R2']);
        $url = route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]);
        $this->get($url)->assertOk()->assertSee('Perlu penyesuaian satuan')->assertSee('Konfirmasi');
        $this->post($this->url(), $this->manualPayload($this->tablet->id, 2))->assertRedirect($url);
        $response = $this->get($url)->assertOk()->assertDontSee('data-racikan-unresolved', false);
        $row = explode('</tr>', explode('data-racikan-component="ingredient"', $response->getContent(), 2)[1], 2)[0];
        $this->assertStringNotContainsString('manual', $row);
        $this->assertStringNotContainsString('otomatis', $row);
        $this->assertStringNotContainsString('data-qty-form', $row);
        $this->assertStringNotContainsString('remove-item', $row);
        $this->assertSame('manual', $this->detail()->billing_resolution);
        $this->assertSame(2, $this->detail()->qty);
    }

    public function test_page_reconciliation_does_not_restore_removed_group_or_change_finalized_cart(): void
    {
        $this->import();
        // Historical fixture from before R2. No current cashier action can remove it.
        $this->trx->detailTransaksis()->delete();
        $this->trx->racikanPosGroups()->update(['is_removed' => true]);
        $url = route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]);
        $this->get($url)->assertOk()->assertDontSee('data-racikan-component', false);
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->trx->forceFill(['finalized_at' => now()])->save();
        $before = $this->trx->fresh()->getAttributes();
        $this->get($url)->assertOk();
        $this->assertSame($before, $this->trx->fresh()->getAttributes());
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_manual_control_cannot_override_proven_automatic_batch_quantity(): void
    {
        $this->postJson($this->url(), $this->manualPayload($this->tablet->id, 1))->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->import();
        $this->assertSame(5, $this->detail()->qty);
        $this->assertSame('automatic', $this->detail()->billing_resolution);
    }

    public function test_cashier_ui_offers_explicit_manual_choice_for_unresolved_units(): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        $this->import();
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()
            ->assertSee('Perlu penyesuaian satuan')->assertSee('Konfirmasi')->assertSee('Satuan tagihan')->assertSee('Jumlah tagihan');
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_other_roles_cannot_import_ingredients(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'dokter', 'status' => 'active', 'email_verified_at' => now()]));
        $this->postJson($this->url(), ['id_eresep' => 'ER-R2'])->assertForbidden();
    }

    public function test_fractional_allopurinol_batch_bills_three_base_tablets_and_deducts_three_once(): void
    {
        $this->tablet->update(['is_default' => false]);
        $this->unit($this->item, 'strip', 10, true);
        $this->item->update(['harga_default' => 5669]);
        $this->ingredient->update(['qty' => '0.25']);
        $before = $this->ingredient->refresh()->getAttributes();
        $this->assertSame('2.5', $this->importDescriptionUsage());
        $this->import();
        $detail = $this->detail();
        $this->assertSame(3, $detail->qty);
        $this->assertSame('tablet', $detail->satuan_snapshot);
        $this->assertSame(567, $detail->harga_satuan);
        $this->assertSame(1701, $detail->subtotal);
        $this->assertSame(1, $detail->stock_factor_snapshot);
        $this->assertSame($before, $this->ingredient->refresh()->getAttributes());
        $this->assertSame(0, $this->import()['added']);
        app(TransaksiPostingService::class)->finalize($this->trx);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(997, $this->item->refresh()->stok);
        $this->assertSame($detail->getAttributes(), $this->detail()->getAttributes());
        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(2701, (int) $payment->gross_amount);
        $this->assertSame(1701, (int) $entries->firstWhere('kode_akun', '411')->nominal);
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(997, $this->item->refresh()->stok);

    }

    private function importDescriptionUsage(): string
    {
        $this->trx->update(['id_eresep' => 'ER-R2']);

        return app(RacikanIngredientImportService::class)->describe($this->trx->fresh())->sole()['total_usage'];
    }

    public function test_half_kaplet_batch_bills_five_base_units_without_package_rounding(): void
    {
        $this->tablet->satuan->update(['kode' => 'kaplet']);
        $this->tablet->update(['is_default' => false]);
        $this->unit($this->item, 'strip', 10, true);
        $this->ingredient->update(['satuan_snapshot' => 'kaplet']);
        $this->import();
        $this->assertSame(5, $this->detail()->qty);
        $this->assertSame('kaplet', $this->detail()->satuan_snapshot);
        $this->assertSame(100, $this->detail()->harga_satuan);
        $this->assertSame(1, $this->detail()->stock_factor_snapshot);
    }

    public function test_unresolved_manual_billing_cannot_choose_a_package_instead_of_base(): void
    {
        $this->tablet->update(['is_default' => false]);
        $strip = $this->unit($this->item, 'strip', 10, true);
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        $this->postJson($this->url(), $this->manualPayload($strip->id, 1))->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->import([$this->ingredient->id => ['item_unit_id' => $this->tablet->id, 'qty' => 3]]);
        $this->assertSame(3, $this->detail()->qty);
        $this->assertSame(1, $this->detail()->stock_factor_snapshot);
    }

    private function import(array $manual = []): array
    {
        return app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R2', $manual);
    }

    private function url(): string
    {
        return route('kasir.pos.racikan.import', $this->trx->id_transaksi);
    }

    private function manualPayload(int $unit, mixed $qty): array
    {
        return ['id_eresep' => 'ER-R2', 'manual' => [$this->ingredient->id => ['item_unit_id' => $unit, 'qty' => $qty]]];
    }

    private function detail(): DetailTransaksi
    {
        return $this->trx->detailTransaksis()->where('e_resep_racikan_ingredient_id', $this->ingredient->id)->sole();
    }

    private function ingredient(array $attributes = []): EResepRacikanIngredient
    {
        return EResepRacikanIngredient::create(array_merge(['id_racikan' => 'RAC-R2', 'id_item' => 'OB-R2',
            'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'nama_item_snapshot' => 'Clinical medicine', 'urutan' => 1], $attributes));
    }

    private function item(string $id): Item
    {
        return Item::create(['id_item' => $id, 'nama_item' => $id, 'tipe_item' => 'obat', 'satuan' => 'tablet',
            'harga_default' => 1000, 'stok' => 1000, 'kode_akun_pendapatan' => '411', 'is_active' => true]);
    }

    private function unit(Item $item, string $code, int $factor, bool $default): ItemUnit
    {
        $unit = Satuan::firstOrCreate(['kode' => $code], ['nama' => $code]);

        return ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id,
            'factor_to_base' => $factor, 'is_default' => $default]);
    }

    private function transaction(string $id): TransaksiPenjualan
    {
        return TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id,
            'id_kasir' => $this->cashier->id_kasir, 'tgl_transaksi' => today(), 'subtotal' => 0, 'diskon' => 0, 'total' => 0]);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id,
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function clinicalPrescription(): void
    {
        $doctor = Dokter::create(['id_dokter' => 'DR-R2',
            'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id, 'spesialisasi' => 'umum']);
        Rme::create(['id_rme' => 'RME-R2', 'id_pasien' => 'PS-R2', 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today()]);
        $this->prescription->forceFill(['source' => 'internal', 'id_rme' => 'RME-R2'])->save();
    }
}
