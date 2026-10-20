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
use App\Models\Rme;
use App\Models\Satuan;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use App\Services\Kasir\RacikanIngredientImportService;
use App\Services\Kasir\RacikanPosComponentService;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use App\Services\TransaksiPostingService;
use Database\Seeders\ItemUnitSeeder;
use Database\Seeders\RacikanPosMasterSeeder;
use Database\Seeders\SatuanSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RacikanPosPackagingFeeTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    private TransaksiPenjualan $trx;

    private EResep $prescription;

    private Item $medicine;

    private Item $packaging;

    private ItemUnit $sheet;

    private EResepRacikan $group;

    private EResepRacikanIngredient $ingredient;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas / Bank', '411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi',
            '414' => 'Potongan Penjualan', '212' => 'Utang Jasa Dokter', '511' => 'Beban Komisi Dokter',
            '213' => 'PPN Keluaran', '113' => 'Dana QRIS dalam Settlement', '521' => 'Beban MDR QRIS'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => (string) $code], ['nama_akun' => $name, 'tipe' => 'pendapatan']);
        }
        $this->seed(RacikanPosMasterSeeder::class);
        Item::findOrFail('JSA010')->update(['harga_default' => 5000, 'stok' => 123]);
        $this->packaging = Item::findOrFail('ITM005');
        $this->packaging->update(['harga_default' => 200, 'stok' => 1000]);
        $this->sheet = $this->packaging->itemUnits()->firstOrFail();
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active', 'email_verified_at' => now()]);
        Kasir::create(['id_kasir' => 'KS-R3', 'user_id' => $user->id, 'shift_jaga' => 1]);
        $this->actingAs($user);
        Pasien::create(['id_pasien' => 'PS-R3', 'no_rm' => 'RM-R3', 'nama_pasien' => 'Racikan patient',
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $this->trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-R3', 'no_transaksi' => 'TRX-R3',
            'id_kasir' => 'KS-R3', 'tgl_transaksi' => today(), 'subtotal' => 0, 'diskon' => 0, 'total' => 0]);
        $this->prescription = EResep::create(['id_eresep' => 'ER-R3', 'id_pasien' => 'PS-R3', 'tgl_eresep' => today()]);
        $this->prescription->forceFill(['source' => 'external', 'status_eresep' => 'final'])->save();
        $this->medicine = Item::create(['id_item' => 'OB-R3', 'nama_item' => 'Paracetamol', 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 1000, 'kode_akun_pendapatan' => '411', 'is_active' => true]);
        $this->unit($this->medicine, 'tablet', 1, true);
        $this->group = $this->group('RAC-A');
        $this->ingredient = $this->group->ingredients()->firstOrFail();
    }

    public function test_first_purchased_group_creates_one_dedicated_fee_with_snapshots(): void
    {
        $this->import();
        $fee = $this->fee();
        $this->assertSame('JSA010', $fee->id_item);
        $this->assertNotSame('JSA001', $fee->id_item);
        $this->assertSame('JASA RACIK', $fee->nama_item_snapshot);
        $this->assertSame(1, $fee->qty);
        $this->assertSame(1, $fee->racikan_fee_slot);
        $this->assertSame(5000, $fee->harga_satuan);
        $this->assertSame(5000, $fee->subtotal);
        $this->assertSame('415', $fee->kode_akun_pendapatan);
        $this->assertSame('jasa', $fee->item_type_snapshot);
        $this->assertSame('automatic', $fee->billing_resolution);
        $this->assertSame('eresep', $fee->source);
        $this->assertNull($fee->e_resep_racikan_id);
        $this->assertNull($fee->e_resep_racikan_ingredient_id);
        $this->assertNull($fee->eresep_item_id);
    }

    public function test_multiple_groups_and_retries_reuse_one_fee(): void
    {
        $this->group('RAC-B');
        $this->group('RAC-C');
        $this->import();
        $id = $this->fee()->id_detail;
        $this->import();
        app(RacikanPosComponentService::class)->synchronize($this->trx);
        $this->assertSame($id, $this->fee()->id_detail);
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'fee')->count());
    }

    public function test_clinical_existence_without_purchased_rows_does_not_charge_fee(): void
    {
        $this->trx->update(['id_eresep' => 'ER-R3', 'id_pasien' => 'PS-R3']);
        app(RacikanPosComponentService::class)->synchronize($this->trx);
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_only_unresolved_ingredients_do_not_charge_fee(): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        $this->assertFalse($this->import()['resolved']);
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNull($this->trx->refresh()->racikan_pos_resolved_at);
    }

    public function test_master_zero_price_blocks_charging_until_explicit_configuration(): void
    {
        Item::findOrFail('JSA010')->update(['harga_default' => 0]);
        $this->postJson($this->importUrl(), ['id_eresep' => 'ER-R3'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertDatabaseCount('racikan_pos_groups', 0);
    }

    public function test_automatic_packaging_persists_group_provenance_and_billing_snapshots(): void
    {
        $this->import();
        $this->package();
        $detail = $this->pack();
        $this->assertSame('RAC-A', $detail->e_resep_racikan_id);
        $this->assertSame('ER-R3', $detail->packagingRacikan->eresep->id_eresep);
        $this->assertNull($detail->e_resep_racikan_ingredient_id);
        $this->assertNull($detail->eresep_item_id);
        $this->assertSame('packaging', $detail->racikan_component_type);
        $this->assertSame('eresep', $detail->source);
        $this->assertSame('lainnya', $detail->item_type_snapshot);
        $this->assertSame('automatic', $detail->billing_resolution);
        $this->assertSame(1, $detail->stock_factor_snapshot);
        $this->assertSame(10, $detail->qty);
        $this->assertSame(200, $detail->harga_satuan);
        $this->assertSame(2000, $detail->subtotal);
        $this->assertSame('416', $detail->kode_akun_pendapatan);
    }

    #[DataProvider('invalidPackagingTypes')]
    public function test_packaging_rejects_obat_and_jasa(string $type): void
    {
        $this->packaging->update(['tipe_item' => $type]);
        $this->postJson($this->importUrl(), ['id_eresep' => 'ER-R3'])->assertUnprocessable();
        $this->assertSame(0, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
    }

    public static function invalidPackagingTypes(): array
    {
        return ['obat' => ['obat'], 'jasa' => ['jasa']];
    }

    public function test_inactive_packaging_is_rejected(): void
    {
        $this->import();
        $this->packaging->update(['is_active' => false]);
        $this->postPackaging( $this->choice())->assertUnprocessable();
    }

    public function test_manual_packaging_rejects_foreign_unit(): void
    {
        $this->import();
        $choice = $this->choice();
        $choice['item_unit_id'] = $this->medicine->itemUnits()->firstOrFail()->id;
        $this->postPackaging( $choice)->assertUnprocessable();
    }

    #[DataProvider('invalidPackagingQuantities')]
    public function test_packaging_rejects_invalid_whole_quantities(mixed $qty): void
    {
        $this->import();
        $choice = $this->choice();
        $choice['qty'] = $qty;
        $this->postPackaging( $choice)->assertUnprocessable();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(RacikanPosComponentService::class)->resolvePackaging($this->trx, 'RAC-A', $choice);
    }

    public static function invalidPackagingQuantities(): array
    {
        return ['zero' => [0], 'fraction' => [1.5], 'fraction string' => ['1.5'], 'negative' => [-1], 'missing' => [null]];
    }

    public function test_automatic_packaging_uses_canonical_item_and_whole_output_count(): void
    {
        $this->mapping();
        $result = $this->import();
        $this->assertTrue($result['resolved']);
        $this->assertSame(10, $this->pack()->qty);
        $this->assertSame('automatic', $this->pack()->billing_resolution);
        $this->assertSame('lembar', $this->pack()->satuan_snapshot);
    }

    public function test_bungkus_automatically_uses_perkamen_without_mapping(): void
    {
        $this->assertTrue($this->import()['resolved']);
        $this->assertSame(10, $this->pack()->qty);
        $this->postPackaging(['mode' => 'none'])->assertUnprocessable();
    }

    public function test_fractional_output_or_non_single_sheet_sale_unit_is_not_automatic(): void
    {
        $this->group->update(['qty_hasil' => '10.5']);
        $this->postJson($this->importUrl(), ['id_eresep' => 'ER-R3'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->group->update(['qty_hasil' => 10]);
        $this->sheet->update(['factor_to_base' => 10]);
        $this->postJson($this->importUrl(), ['id_eresep' => 'ER-R3'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_packaging_without_purchased_ingredient_is_rejected(): void
    {
        $this->trx->update(['id_eresep' => 'ER-R3', 'id_pasien' => 'PS-R3']);
        $this->postPackaging( $this->choice())->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_marker_completes_with_automatic_packaging(): void
    {
        $this->import();
        $state = $this->trx->racikanPosGroups()->sole();
        $this->assertNotNull($state->ingredients_resolved_at);
        $this->assertTrue($state->packaging_required);
        $this->assertNotNull($state->packaging_resolved_at);
        $this->assertNotNull($this->trx->refresh()->racikan_pos_resolved_at);
    }

    public function test_bottle_output_records_no_packaging_without_cashier_decision(): void
    {
        $this->group->update(['satuan_hasil_snapshot' => 'botol']);
        $this->import();
        $this->assertFalse($this->trx->racikanPosGroups()->sole()->packaging_required);
        $this->assertSame(0, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
    }

    public function test_packaging_retry_preserves_identity_price_and_factor(): void
    {
        $this->import();
        $this->package();
        $before = $this->pack()->getAttributes();
        $this->packaging->update(['harga_default' => 999]);
        $this->sheet->update(['factor_to_base' => 2]);
        $this->unit($this->packaging, 'pcs', 1, false);
        $this->package();
        $this->assertSame($before, $this->pack()->getAttributes());
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
    }

    public function test_cashier_cannot_override_output_derived_packaging_quantity(): void
    {
        $this->import();
        $this->package();
        $id = $this->pack()->id_detail;
        $choice = $this->choice();
        $choice['qty'] = 12;
        $this->postPackaging( $choice)->assertUnprocessable();
        $this->assertSame($id, $this->pack()->id_detail);
        $this->assertSame(10, $this->pack()->qty);
        $this->assertSame(12000, $this->trx->refresh()->total);
    }

    public function test_cashier_cannot_substitute_another_packaging_item(): void
    {
        $this->import();
        $this->package();
        $other = Item::create(['id_item' => 'ITM-B', 'nama_item' => 'Kemasan lain', 'tipe_item' => 'lainnya',
            'satuan' => 'pcs', 'harga_default' => 300, 'stok' => 1000, 'kode_akun_pendapatan' => '416', 'is_active' => true]);
        $unit = $this->unit($other, 'pcs', 1, true);
        $this->postPackaging( ['mode' => 'manual', 'id_item' => 'ITM-B', 'item_unit_id' => $unit->id, 'qty' => 2])->assertUnprocessable();
        $this->assertSame('ITM005', $this->pack()->id_item);
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
    }

    public function test_one_group_removal_keeps_fee_and_preserves_other_rows_and_clinical_history(): void
    {
        $this->group('RAC-B');
        $ordinary = EResepItem::create(['id_eresep' => 'ER-R3', 'id_item' => 'OB-R3', 'qty' => 2]);
        app(PosCartService::class)->attachEresep($this->trx, 'ER-R3', [$ordinary->id]);
        $manual = $this->ordinaryDetail(['source' => 'manual']);
        $clinical = $this->group->refresh()->getAttributes();
        $this->import();
        $this->package();
        $this->package('RAC-B');
        $feeBefore = $this->fee()->getAttributes();
        $this->postJson($this->removeUrl(), [])->assertOk();
        $this->assertSame($feeBefore, $this->fee()->getAttributes());
        $this->assertSame(0, $this->trx->detailTransaksis()->whereHas('racikanIngredient', fn ($q) => $q->where('id_racikan', 'RAC-A'))->count());
        $this->assertSame(0, $this->trx->detailTransaksis()->where('e_resep_racikan_id', 'RAC-A')->count());
        $this->assertSame(1, $this->trx->detailTransaksis()->whereHas('racikanIngredient', fn ($q) => $q->where('id_racikan', 'RAC-B'))->count());
        $this->assertNotNull($manual->fresh());
        $this->assertSame(1, $this->trx->detailTransaksis()->where('eresep_item_id', $ordinary->id)->count());
        $this->assertSame($clinical, $this->group->refresh()->getAttributes());
        $this->assertNotNull($this->ingredient->fresh());
        $this->assertTrue($this->trx->racikanPosGroups()->where('e_resep_racikan_id', 'RAC-A')->sole()->is_removed);
    }

    public function test_last_group_removal_deletes_all_components_and_retry_never_restores_them(): void
    {
        $this->import();
        $this->package();
        $this->postJson($this->removeUrl(), [])->assertOk();
        $this->postJson($this->removeUrl(), [])->assertOk();
        $this->assertSame(0, $this->import()['added']);
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertSame(0, $this->trx->refresh()->total);
        $this->assertSame(1000, $this->packaging->refresh()->stok);
        $this->assertSame(1000, $this->medicine->refresh()->stok);
    }

    public function test_removal_is_remembered_while_other_group_still_unresolved(): void
    {
        $other = $this->group('RAC-B');
        $other->ingredients()->update(['satuan_snapshot' => 'mg']);
        $this->import();
        $this->postJson($this->removeUrl(), [])->assertOk()->assertJson(['resolved' => false]);
        $this->import();
        $this->assertSame(0, $this->trx->detailTransaksis()->where('e_resep_racikan_ingredient_id', $this->ingredient->id)->count());
        $this->assertSame(0, $this->trx->detailTransaksis()->where('racikan_component_type', 'fee')->count());
    }

    #[DataProvider('genericComponentMutations')]
    public function test_generic_mutation_paths_reject_all_racikan_components(string $type, string $action): void
    {
        $this->import();
        $this->package();
        $detail = $this->trx->detailTransaksis()->where('racikan_component_type', $type)->sole();
        $before = $detail->getAttributes();
        $payload = match ($action) {
            'qty' => ['qty' => 2], 'unit' => ['satuan' => 'tablet'], default => []
        };
        $this->post(route('kasir.pos.items.'.$action, [$this->trx->id_transaksi, $detail->id_detail]), $payload)->assertSessionHasErrors('items');
        $this->assertSame($before, $detail->refresh()->getAttributes());
    }

    public static function genericComponentMutations(): array
    {
        $cases = [];
        foreach (['ingredient', 'packaging', 'fee'] as $type) {
            foreach (['qty', 'unit', 'remove'] as $action) {
                $cases[$type.' '.$action] = [$type, $action];
            }
        }

        return $cases;
    }

    public function test_prescription_removal_service_cannot_remove_single_racikan_component(): void
    {
        $this->import();
        $id = $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->sole()->id_detail;
        $this->expectException(RuntimeException::class);
        app(PosCartService::class)->removeEresepDetail($this->trx, $id);
    }

    public function test_reserved_fee_item_cannot_be_added_manually(): void
    {
        $this->post(route('kasir.pos.items.add', $this->trx->id_transaksi), ['id_item' => 'JSA010'])->assertSessionHasErrors('items');
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_database_unique_key_rejects_second_fee(): void
    {
        $this->import();
        $fee = $this->fee();
        $this->expectException(QueryException::class);
        DetailTransaksi::create($fee->only($fee->getFillable()));
    }

    public function test_packaging_and_fee_stock_effects_use_snapshots_once(): void
    {
        $this->import();
        $this->package();
        $this->sheet->update(['factor_to_base' => 99]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(990, $this->packaging->refresh()->stok);
        $this->assertSame(995, $this->medicine->refresh()->stok);
        $this->assertSame(123, Item::findOrFail('JSA010')->stok);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_cashier_cannot_replace_lembar_with_nondefault_packaging_unit(): void
    {
        $this->import();
        $unit = $this->unit($this->packaging, 'pak', 10, false);
        $this->postPackaging( ['mode' => 'manual', 'id_item' => 'ITM005', 'item_unit_id' => $unit->id, 'qty' => 2])->assertUnprocessable();
        $this->assertSame(1, $this->pack()->stock_factor_snapshot);
        $this->assertSame(200, $this->pack()->harga_satuan);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(990, $this->packaging->refresh()->stok);
    }

    public function test_finalized_cart_rejects_group_removal_packaging_and_fee_sync(): void
    {
        $this->import();
        $this->package();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $before = $this->trx->detailTransaksis()->get()->toArray();
        $this->postJson($this->removeUrl(), [])->assertConflict();
        $this->postPackaging( $this->choice())->assertConflict();
        $this->assertSame($before, $this->trx->detailTransaksis()->get()->toArray());
        $this->expectException(RuntimeException::class);
        app(RacikanPosComponentService::class)->synchronize($this->trx);
    }

    #[DataProvider('invalidFinalStates')]
    public function test_finalization_rejects_malformed_racikan_state_without_stock_or_payment(string $corruption): void
    {
        $this->import();
        $this->package();
        match ($corruption) {
            'missing fee' => $this->fee()->delete(),
            'orphan fee' => $this->trx->detailTransaksis()->where('racikan_component_type', '!=', 'fee')->delete(),
            'orphan packaging' => $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->delete(),
            'missing packaging' => $this->pack()->delete(),
            'wrong ingredient item' => $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->update(['id_item' => 'ITM005']),
            'wrong fee quantity' => $this->fee()->update(['qty' => 2]),
            'invalid snapshot' => $this->pack()->update(['stock_factor_snapshot' => null]),
            'wrong source' => $this->pack()->update(['source' => 'manual']),
            'missing ingredient' => $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->delete(),
        };
        $this->postJson(route('kasir.transaksi.finalize', $this->trx->id_transaksi))->assertUnprocessable();
        $this->assertNull($this->trx->refresh()->finalized_at);
        $this->assertSame(1000, $this->medicine->refresh()->stok);
        $this->assertSame(1000, $this->packaging->refresh()->stok);
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public static function invalidFinalStates(): array
    {
        return array_combine($cases = ['missing fee', 'orphan fee', 'orphan packaging', 'missing packaging',
            'wrong ingredient item', 'wrong fee quantity', 'invalid snapshot', 'wrong source', 'missing ingredient'], array_map(fn ($case) => [$case], $cases));
    }

    public function test_pending_packaging_blocks_finalization_even_if_marker_is_forged(): void
    {
        $this->import();
        $this->trx->racikanPosGroups()->update(['packaging_required' => null, 'packaging_resolved_at' => null]);
        $this->trx->update(['racikan_pos_resolved_at' => now()]);
        $this->postJson(route('kasir.transaksi.finalize', $this->trx->id_transaksi))->assertUnprocessable();
        $this->assertSame(1000, $this->medicine->refresh()->stok);
    }

    public function test_fee_snapshots_survive_master_price_change_on_retry(): void
    {
        $this->import();
        $before = $this->fee()->getAttributes();
        Item::findOrFail('JSA010')->update(['harga_default' => 7500]);
        $this->import();
        $this->assertSame($before, $this->fee()->getAttributes());
    }

    public function test_insufficient_packaging_stock_rolls_back_resolution_and_marker(): void
    {
        $this->packaging->update(['stok' => 9]);
        $this->postJson($this->importUrl(), ['id_eresep' => 'ER-R3'])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNull($this->trx->refresh()->racikan_pos_resolved_at);
    }

    public function test_cash_payment_posts_fee_and_packaging_gross_without_doctor_allocation(): void
    {
        $this->trx->update(['diskon' => 10]);
        $this->import();
        $this->package();
        $this->assertSame(12000, $this->trx->refresh()->subtotal);
        $this->assertSame(10800, $this->trx->total);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(5000, (int) $entries->firstWhere('kode_akun', '415')->nominal);
        $this->assertSame('K', $entries->firstWhere('kode_akun', '415')->posisi_dr_cr);
        $this->assertSame(2000, (int) $entries->firstWhere('kode_akun', '416')->nominal);
        $this->assertSame(5000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertFalse($entries->contains('kode_akun', '417'));
        $this->assertSame(1200, (int) $entries->firstWhere('kode_akun', '414')->nominal);
        $this->assertFalse($entries->contains('kode_akun', '212'));
        $this->assertFalse($entries->contains('kode_akun', '511'));
        $this->assertSame(12000, (int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(12000, (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertCount(5, $entries);
        $this->assertSame(1, PrescriptionPickupQueue::count());
        $this->assertSame(990, $this->packaging->refresh()->stok);
    }

    public function test_qris_success_and_duplicate_webhook_preserve_revenue_and_stock(): void
    {
        $this->trx->update(['diskon' => 10]);
        $this->import();
        $this->package();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $payment = Pembayaran::create(['id_pembayaran' => 'PAY-R3', 'id_transaksi' => 'TRX-R3', 'order_id' => 'ORDER-R3',
            'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 10800, 'net_amount' => 10800]);
        $payload = ['order_id' => 'ORDER-R3', 'transaction_status' => 'settlement', 'gross_amount' => '10800',
            'transaction_id' => 'MID-R3', 'settlement_time' => '2026-10-06 12:00:00'];
        app(MidtransWebhookService::class)->handle($payload);
        app(MidtransWebhookService::class)->handle($payload);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(5000, (int) $entries->firstWhere('kode_akun', '415')->nominal);
        $this->assertSame(2000, (int) $entries->firstWhere('kode_akun', '416')->nominal);
        $this->assertSame(5000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertFalse($entries->contains('kode_akun', '417'));
        $this->assertSame(1200, (int) $entries->firstWhere('kode_akun', '414')->nominal);
        $this->assertSame(10724, (int) $entries->firstWhere('kode_akun', '113')->nominal);
        $this->assertSame(76, (int) $entries->firstWhere('kode_akun', '521')->nominal);
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertCount(6, $entries);
        $this->assertSame(990, $this->packaging->refresh()->stok);
        $this->assertSame(995, $this->medicine->refresh()->stok);
        $this->assertSame(1, PrescriptionPickupQueue::count());
    }

    public function test_consultation_allocation_remains_unchanged_in_mixed_discounted_sale(): void
    {
        $this->clinicalIdentity();
        $ordinary = EResepItem::create(['id_eresep' => 'ER-R3', 'id_item' => 'OB-R3', 'qty' => 2]);
        app(PosCartService::class)->attachEresep($this->trx, 'ER-R3', [$ordinary->id]);
        $consultation = Item::create(['id_item' => 'JSA001', 'nama_item' => 'KONSULTASI DOKTER', 'tipe_item' => 'jasa',
            'satuan' => 'layanan', 'harga_default' => 100000, 'stok' => 0, 'kode_akun_pendapatan' => '412', 'is_active' => true]);
        $this->ordinaryDetail(['id_item' => $consultation->id_item, 'qty' => 1, 'harga_satuan' => 100000,
            'subtotal' => 100000, 'kode_akun_pendapatan' => '412']);
        $this->trx->update(['diskon' => 10]);
        $this->import();
        $this->package();
        $this->assertSame(114000, $this->trx->refresh()->subtotal);
        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(54000, (int) $entries->firstWhere('kode_akun', '212')->nominal);
        $this->assertSame(36000, (int) $entries->firstWhere('kode_akun', '412')->nominal);
        $this->assertSame(5000, (int) $entries->firstWhere('kode_akun', '415')->nominal);
        $this->assertSame(1400, (int) $entries->firstWhere('kode_akun', '414')->nominal);
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
    }

    public function test_master_seeder_is_idempotent_and_preserves_configured_prices_stock_and_units(): void
    {
        $fee = Item::findOrFail('JSA010');
        $this->seed(RacikanPosMasterSeeder::class);
        $this->assertSame(5000, $fee->refresh()->harga_default);
        $this->assertSame(123, $fee->stok);
        $this->assertSame(200, $this->packaging->refresh()->harga_default);
        $this->assertSame(1000, $this->packaging->stok);
        $this->assertSame(1, $this->packaging->itemUnits()->count());
        $this->assertNull(Setting::get('racikan_packaging_mappings'));
    }

    public function test_legacy_unit_seeder_rerun_preserves_explicit_racikan_master_units(): void
    {
        $this->seed(SatuanSeeder::class);
        $beforePackaging = $this->packaging->itemUnits()->get()->toArray();
        $fee = Item::findOrFail('JSA010');
        $beforeFee = $fee->itemUnits()->get()->toArray();
        $this->seed(ItemUnitSeeder::class);
        $this->assertSame($beforePackaging, $this->packaging->itemUnits()->get()->toArray());
        $this->assertSame($beforeFee, $fee->itemUnits()->get()->toArray());
    }

    public function test_group_removal_deletes_every_ingredient_not_only_first_item(): void
    {
        $second = EResepRacikanIngredient::create(['id_racikan' => 'RAC-A', 'id_item' => 'OB-R3',
            'qty' => 1, 'satuan_snapshot' => 'tablet', 'urutan' => 2]);
        $this->import();
        $this->package();
        $this->postJson($this->removeUrl(), [])->assertOk();
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertNotNull($this->ingredient->fresh());
        $this->assertNotNull($second->fresh());
    }

    public function test_pending_ingredient_prevents_marker_even_after_packaging_and_fee_resolution(): void
    {
        EResepRacikanIngredient::create(['id_racikan' => 'RAC-A', 'id_item' => 'OB-R3', 'qty' => 250,
            'satuan_snapshot' => 'mg', 'urutan' => 2]);
        $this->import();
        $this->package();
        $this->assertNull($this->trx->refresh()->racikan_pos_resolved_at);
        $this->postJson(route('kasir.transaksi.finalize', 'TRX-R3'))->assertUnprocessable();
    }

    public function test_ordinary_manual_removal_stays_available_with_purchased_racikan(): void
    {
        $manual = $this->ordinaryDetail();
        $this->import();
        $this->post(route('kasir.pos.items.remove', ['TRX-R3', $manual->id_detail]))->assertRedirect();
        $this->assertNull($manual->fresh());
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->count());
        $this->assertSame(1, $this->fee()->qty);
    }

    public function test_master_seeder_refuses_second_perkamen_when_existing_master_has_another_code(): void
    {
        $this->sheet->delete();
        $this->packaging->delete();
        $existing = Item::create(['id_item' => 'ITM-EXISTING', 'nama_item' => 'Kertas Perkamen', 'tipe_item' => 'lainnya',
            'satuan' => 'lembar', 'harga_default' => 350, 'stok' => 99, 'kode_akun_pendapatan' => '416', 'is_active' => true]);
        $this->unit($existing, 'lembar', 1, true);
        try {
            $this->seed(RacikanPosMasterSeeder::class);
            $this->fail('Seeder must not create duplicate packaging.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('kode lain', $exception->getMessage());
        }
        $this->assertNull(Item::find('ITM005'));
        $this->assertSame(350, $existing->refresh()->harga_default);
    }

    public function test_prescription_badges_belong_to_ordinary_rows_and_racikan_parent_only(): void
    {
        $ordinary = EResepItem::create(['id_eresep' => 'ER-R3', 'id_item' => 'OB-R3', 'qty' => 2]);
        app(PosCartService::class)->attachEresep($this->trx, 'ER-R3', [$ordinary->id]);
        $this->import();
        $this->package();
        $service = Item::create(['id_item' => 'JSA-C', 'nama_item' => 'Treatment C', 'tipe_item' => 'jasa',
            'satuan' => 'layanan', 'harga_default' => 1000, 'stok' => 0, 'kode_akun_pendapatan' => '412', 'is_active' => true]);
        $this->ordinaryDetail(['id_item' => $service->id_item, 'nama_item_snapshot' => 'Treatment C']);
        $html = $this->get(route('kasir.pos.index', ['trx' => 'TRX-R3']))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $parent = $xpath->query('//tr[@data-racikan-group]');
        $this->assertSame(1, $parent->length);
        $this->assertStringContainsString('E-RESEP', $parent->item(0)->textContent);
        foreach ($xpath->query('//tr[@data-racikan-component]') as $row) {
            $this->assertStringNotContainsString('E-RESEP', mb_strtoupper($row->textContent));
        }
        $this->assertSame(2, $xpath->query('//span[translate(normalize-space(.), "eresep", "ERESEP")="E-RESEP"]')->length);
        foreach ($xpath->query('//tr[td//text()[contains(., "Treatment C")]]') as $row) {
            $this->assertStringNotContainsString('E-RESEP', mb_strtoupper($row->textContent));
        }
    }

    public function test_cashier_ui_groups_components_and_exposes_whole_group_removal(): void
    {
        $this->import();
        $this->get(route('kasir.pos.index', ['trx' => 'TRX-R3']))->assertOk()->assertSee('Puyer RAC-A')
            ->assertSee('<tr class="hover:bg-slate-50" data-racikan-group>', false)
            ->assertDontSee('<tr class="bg-slate-50" data-racikan-group>', false)
            ->assertSee('RACIKAN: Puyer RAC-A')->assertSee('py-2 pl-8 pr-4', false)
            ->assertDontSee('Pilih kemasan')->assertSee('Hapus')->assertDontSee('Hapus racikan')
            ->assertSee('action="'.$this->removeUrl().'"', false)
            ->assertSee('<button type="submit" class="inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1 text-xs font-semibold text-red-700 hover:bg-red-100 whitespace-nowrap">Hapus</button>', false)
            ->assertDontSee('Tidak memerlukan kemasan');
        $this->package();
        $this->get(route('kasir.pos.index', ['trx' => 'TRX-R3']))->assertOk()->assertSee('Kertas Perkamen')->assertSee('data-racikan-component="packaging"', false)->assertSee('data-racikan-component="fee"', false)->assertSee('JASA RACIK')->assertDontSee('1 kali per transaksi');
    }

    public function test_new_group_state_migration_rollback_preserves_existing_transactions(): void
    {
        $migration = require database_path('migrations/2026_10_06_010000_create_racikan_pos_groups.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('racikan_pos_groups'));
        $this->assertNotNull($this->trx->fresh());
        $migration->up();
        $this->assertTrue(Schema::hasIndex('racikan_pos_groups', 'racikan_pos_group_unique'));
        $this->assertDatabaseCount('racikan_pos_groups', 0);
    }

    #[DataProvider('outputUnits')]
    public function test_output_unit_rule_is_exact_and_case_insensitive(string $unit, bool $required): void
    {
        $this->group->update(['satuan_hasil_snapshot' => $unit]);
        $this->assertTrue($this->import()['resolved']);
        $this->assertSame($required ? 1 : 0, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
        $this->assertSame($required, $this->trx->racikanPosGroups()->sole()->packaging_required);
    }

    public static function outputUnits(): array
    {
        return [[' BUNGKUS ', true], ['puyer', true], ['Puyer', true], ['botol', false], ['kapsul', false], ['bungkus besar', false]];
    }

    public function test_unrelated_legacy_mapping_does_not_select_other_materials(): void
    {
        Setting::set('racikan_packaging_mappings', json_encode(['bungkus' => ['id_item' => 'OB-R3', 'unit_code' => 'tablet', 'units_per_output' => 4]]));
        $this->import();
        $this->assertSame('ITM005', $this->pack()->id_item);
        $this->assertSame(10, $this->pack()->qty);
    }

    public function test_missing_canonical_master_fails_atomically_without_substitution(): void
    {
        $this->packaging->delete();
        $this->postJson($this->importUrl(), ['id_eresep' => 'ER-R3'])->assertUnprocessable()->assertDontSee('SQLSTATE');
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertDatabaseCount('racikan_pos_groups', 0);
    }

    public function test_old_cashier_omission_is_replaced_by_automatic_policy(): void
    {
        $this->import();
        $this->pack()->delete();
        $this->trx->racikanPosGroups()->update(['packaging_required' => false]);
        $this->package();
        $this->assertSame('ITM005', $this->pack()->id_item);
        $this->assertSame(10, $this->pack()->qty);
        $this->assertTrue($this->trx->racikanPosGroups()->sole()->packaging_required);
    }

    public function test_legacy_unrelated_packaging_is_replaced_only_on_editable_reconciliation(): void
    {
        $this->import();
        $other = Item::create(['id_item' => 'ITM-GLOVES', 'nama_item' => 'Sarung Tangan', 'tipe_item' => 'lainnya',
            'satuan' => 'pcs', 'harga_default' => 300, 'stok' => 1000, 'kode_akun_pendapatan' => '416', 'is_active' => true]);
        $this->pack()->update(['id_item' => $other->id_item, 'satuan_snapshot' => 'pcs']);
        $this->package();
        $this->assertSame('ITM005', $this->pack()->id_item);
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
        $this->get(route('kasir.pos.index', ['trx' => 'TRX-R3']))->assertOk()->assertDontSee('Sarung Tangan')
            ->assertDontSee('name="mode"', false)->assertDontSee('name="expected_packaging"', false);
    }

    private function import(): array
    {
        return app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
    }

    private function package(string $groupId = 'RAC-A'): void
    {
        app(RacikanPosComponentService::class)->synchronize($this->trx);
    }

    private function choice(): array
    {
        return ['mode' => 'manual', 'id_item' => 'ITM005', 'item_unit_id' => $this->sheet->id, 'qty' => 10];
    }

    private function pack(): DetailTransaksi
    {
        return $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->where('e_resep_racikan_id', 'RAC-A')->sole();
    }

    private function fee(): DetailTransaksi
    {
        return $this->trx->detailTransaksis()->where('racikan_component_type', 'fee')->sole();
    }

    private function importUrl(): string
    {
        return route('kasir.pos.racikan.import', 'TRX-R3');
    }

    private function postPackaging(array $choice)
    {
        return $this->postJson($this->packageUrl(), $choice);
    }

    private function packageUrl(): string
    {
        return route('kasir.pos.racikan.packaging', ['TRX-R3', 'RAC-A']);
    }

    private function removeUrl(): string
    {
        return route('kasir.pos.racikan.remove', ['TRX-R3', 'RAC-A']);
    }

    private function group(string $id): EResepRacikan
    {
        $group = EResepRacikan::create(['id_racikan' => $id, 'id_eresep' => 'ER-R3', 'nama_racikan' => 'Puyer '.$id,
            'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus', 'aturan_pakai' => '3 kali sehari', 'urutan' => 1]);
        EResepRacikanIngredient::create(['id_racikan' => $id, 'id_item' => 'OB-R3', 'nama_item_snapshot' => 'Paracetamol',
            'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'urutan' => 1]);

        return $group;
    }

    private function unit(Item $item, string $code, int $factor, bool $default): ItemUnit
    {
        $unit = Satuan::firstOrCreate(['kode' => $code], ['nama' => $code]);

        return ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => $factor, 'is_default' => $default]);
    }

    private function ordinaryDetail(array $values = []): DetailTransaksi
    {
        return DetailTransaksi::create(array_merge(['id_transaksi' => 'TRX-R3', 'id_item' => 'OB-R3', 'qty' => 1,
            'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => '411', 'source' => 'manual'], $values));
    }

    private function mapping(): void
    {
        Setting::set('racikan_packaging_mappings', json_encode(['bungkus' => [
            'id_item' => 'ITM005', 'unit_code' => 'lembar', 'units_per_output' => 1,
        ]]));
    }

    private function clinicalIdentity(): void
    {
        $doctor = Dokter::create(['id_dokter' => 'DR-R3', 'user_id' => User::factory()->create(['role' => 'dokter'])->id, 'spesialisasi' => 'umum']);
        Rme::create(['id_rme' => 'RME-R3', 'id_pasien' => 'PS-R3', 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today()]);
        $this->prescription->forceFill(['id_rme' => 'RME-R3', 'source' => 'internal'])->save();
    }
}
