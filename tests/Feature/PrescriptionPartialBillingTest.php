<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\PosBillingExclusion;
use App\Models\PosPrescriptionBillingQuantity;
use App\Models\Rme;
use App\Models\Satuan;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use App\Services\Kasir\PrescriptionBillingQuantityService;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use App\Services\TransaksiPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrescriptionPartialBillingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(int $stock = 100): array
    {
        foreach (['111' => 'Kas / Bank', '112' => 'Bank', '113' => 'Dana QRIS dalam Settlement',
            '411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi',
            '414' => 'Potongan Penjualan', '212' => 'Utang Jasa Dokter', '521' => 'Beban MDR QRIS'] as $code => $name) {
            DB::table('coas')->updateOrInsert(['kode_akun' => $code], ['nama_akun' => $name]);
        }
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $cashier = Kasir::create(['id_kasir' => 'KS-PARTIAL', 'user_id' => $user->id]);
        $doctor = Dokter::create(['id_dokter' => 'DR-PARTIAL', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $patient = Pasien::create(['id_pasien' => 'PS-PARTIAL', 'no_rm' => 'RM-PARTIAL', 'nama_pasien' => 'Patient', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $rme = Rme::create(['id_rme' => 'RME-PARTIAL', 'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
        $rx = new EResep(['id_eresep' => 'RX-PARTIAL', 'id_rme' => $rme->id_rme,
            'id_pasien' => $patient->id_pasien, 'tgl_eresep' => today(), 'status_eresep' => 'final', 'source' => 'internal']);
        $rx->status_eresep = 'final';
        $rx->source = 'internal';
        $rx->save();
        Item::create(['id_item' => 'JSA001', 'nama_item' => 'Konsultasi Dokter', 'tipe_item' => 'jasa',
            'satuan' => 'layanan', 'harga_default' => 100000, 'stok' => 0, 'is_active' => true, 'kode_akun_pendapatan' => '412']);
        $item = Item::create(['id_item' => 'OBT-PARTIAL', 'nama_item' => 'Obat Uji', 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => $stock, 'is_active' => true, 'kode_akun_pendapatan' => '411']);
        $unit = Satuan::create(['kode' => 'tablet', 'nama' => 'Tablet']);
        $mapping = ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => 1, 'is_default' => true]);
        $source = EResepItem::create(['id_eresep' => $rx->id_eresep, 'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => 'tablet', 'qty' => 10, 'dosis' => '1 tablet']);
        $this->actingAs($user);

        return compact('user', 'cashier', 'rme', 'rx', 'item', 'source', 'mapping');
    }

    private function select(array $f, array $quantities = []): TransaksiPenjualan
    {
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $f['rme']->id_rme,
            'prescription_quantities' => $quantities])->assertSessionHasNoErrors();

        return TransaksiPenjualan::where('id_rme', $f['rme']->id_rme)->sole();
    }

    private function detail(TransaksiPenjualan $trx, EResepItem $source): DetailTransaksi
    {
        return $trx->detailTransaksis()->where('eresep_item_id', $source->id)->sole();
    }

    private function quantity(TransaksiPenjualan $trx, EResepItem $source, mixed $qty)
    {
        return $this->post(route('kasir.pos.items.qty', [$trx, $this->detail($trx, $source)->id_detail]), ['qty' => $qty]);
    }

    public function test_partial_quantity_can_increase_to_limit_and_survives_reload_reimport_and_repair(): void
    {
        $f = $this->fixture();
        $before = $f['source']->fresh()->getAttributes();
        $trx = $this->select($f);
        foreach ([5, 8, 10, 5] as $qty) {
            $this->quantity($trx, $f['source'], $qty)->assertSessionHasNoErrors();
            $this->assertSame($qty, $this->detail($trx, $f['source'])->qty);
        }
        $this->get(route('kasir.pos.index', ['trx' => $trx->id_transaksi]))->assertOk()
            ->assertSee('Diresepkan: 10 tablet')->assertSee('Dibeli sebagian: 5 dari 10')->assertSee('Terapkan');
        $html = $this->get(route('kasir.pos.index', ['trx' => $trx->id_transaksi]))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@data-prescription-qty-form]')->item(0);
        $this->assertNotNull($form);
        $this->assertFalse($form->hasAttribute('data-qty-form'));
        $qtyInput = $xpath->query('.//input[@name="qty"]', $form)->item(0);
        $this->assertSame('1', $qtyInput->getAttribute('step'));
        $this->assertSame('10', $qtyInput->getAttribute('max'));
        $this->assertSame(1, $xpath->query('.//button[@type="submit"]', $form)->length);
        $this->select($f);
        $this->detail($trx, $f['source'])->delete();
        $this->get(route('kasir.pos.index', ['trx' => $trx->id_transaksi]))->assertOk();
        $this->assertSame(5, $this->detail($trx, $f['source'])->qty);
        $this->assertSame(5000, $this->detail($trx, $f['source'])->subtotal);
        $this->assertSame($before, $f['source']->fresh()->getAttributes());
        $this->assertSame(1, PosPrescriptionBillingQuantity::count());
        $this->assertSame($f['user']->id, PosPrescriptionBillingQuantity::sole()->created_by);
    }

    public static function invalidQuantities(): array
    {
        return [[11], [0], [-1], ['1.5']];
    }

    #[DataProvider('invalidQuantities')]
    public function test_invalid_quantity_cannot_mutate_billing(mixed $qty): void
    {
        $f = $this->fixture();
        $trx = $this->select($f, [$f['source']->id => 5]);
        $before = $this->detail($trx, $f['source'])->getAttributes();
        $this->quantity($trx, $f['source'], $qty)->assertSessionHasErrors();
        $this->assertSame($before, $this->detail($trx, $f['source'])->getAttributes());
        $this->assertSame(5, PosPrescriptionBillingQuantity::sole()->billed_qty);
    }

    public function test_explicit_initial_partial_selection_passes_real_stock_preflight_atomically(): void
    {
        $f = $this->fixture(5);
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $f['rme']->id_rme])->assertSessionHasErrors('transaksi');
        $this->assertDatabaseCount('transaksi_penjualans', 0);
        $this->assertDatabaseCount('detail_transaksis', 0);
        $trx = $this->select($f, [$f['source']->id => 5]);
        $this->assertSame(5, $this->detail($trx, $f['source'])->qty);
        $this->assertSame(5, $f['item']->fresh()->stok);
        app(TransaksiPostingService::class)->finalize($trx);
        $this->assertSame(0, $f['item']->fresh()->stok);
        $this->assertSame(10, $f['source']->fresh()->qty);
    }

    public function test_exclusion_wins_and_keeps_the_original_prescription(): void
    {
        $f = $this->fixture();
        $trx = $this->select($f, [$f['source']->id => 5]);
        $this->post(route('kasir.pos.items.remove', [$trx, $this->detail($trx, $f['source'])->id_detail]))->assertSessionHasNoErrors();
        $this->select($f);
        $this->assertDatabaseCount('pos_prescription_billing_quantities', 0);
        $this->assertSame(0, $trx->detailTransaksis()->where('eresep_item_id', $f['source']->id)->count());
        $this->assertDatabaseHas('pos_billing_exclusions', ['source_type' => PosBillingExclusion::PRESCRIPTION_ITEM, 'source_id' => (string) $f['source']->id]);
        $this->assertSame(10, $f['source']->fresh()->qty);
    }

    public function test_aggregate_stock_failure_rolls_back_every_initial_quantity_and_clinical_row(): void
    {
        $f = $this->fixture(5);
        $second = EResepItem::create($f['source']->only(['id_eresep', 'id_item', 'nama_item_snapshot', 'satuan_snapshot', 'qty']));
        $this->get(route('kasir.pos.index'))->assertOk()
            ->assertSee('Jumlah obat yang dibeli')->assertSee('prescription_quantities['.$f['source']->id.']', false);
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $f['rme']->id_rme,
            'prescription_quantities' => [$f['source']->id => 5, $second->id => 1]])->assertSessionHasErrors('transaksi');
        $this->assertDatabaseCount('transaksi_penjualans', 0);
        $this->assertDatabaseCount('detail_transaksis', 0);
        $this->assertDatabaseCount('pos_prescription_billing_quantities', 0);
        $this->assertSame(5, $f['item']->fresh()->stok);
    }

    public function test_same_item_prescription_lines_keep_distinct_quantities_across_interleaved_import_and_update(): void
    {
        $f = $this->fixture();
        $second = EResepItem::create($f['source']->only(['id_eresep', 'id_item', 'nama_item_snapshot', 'satuan_snapshot', 'qty']));
        $trx = $this->select($f, [$f['source']->id => 5, $second->id => 3]);
        foreach ([4, 2, 5] as $qty) {
            $this->quantity($trx, $f['source'], $qty)->assertSessionHasNoErrors();
            $this->select($f);
        }
        $this->assertSame(5, $this->detail($trx, $f['source'])->qty);
        $this->assertSame(3, $this->detail($trx, $second)->qty);
        $this->assertSame(2, PosPrescriptionBillingQuantity::count());
        $this->assertSame(2, $trx->detailTransaksis()->whereNotNull('eresep_item_id')->count());
    }

    public function test_changed_master_price_and_conversion_do_not_reinterpret_saved_billing(): void
    {
        $f = $this->fixture();
        $trx = $this->select($f, [$f['source']->id => 5]);
        $f['item']->update(['harga_default' => 7000]);
        $f['mapping']->update(['factor_to_base' => 20]);
        $this->quantity($trx, $f['source'], 8)->assertSessionHasNoErrors();
        $this->detail($trx, $f['source'])->delete();
        $this->select($f);
        $detail = $this->detail($trx, $f['source']);
        $this->assertSame(1000, $detail->harga_satuan);
        $this->assertSame(8000, $detail->subtotal);
        $this->assertSame(1, $detail->stock_factor_snapshot);
        app(TransaksiPostingService::class)->finalize($trx);
        $this->assertSame(92, $f['item']->fresh()->stok);
    }

    public function test_wrong_cashier_ambiguous_provenance_and_crafted_binding_requests_are_rejected(): void
    {
        $f = $this->fixture();
        $trx = $this->select($f);
        $detail = $this->detail($trx, $f['source']);
        $other = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        Kasir::create(['id_kasir' => 'KS-OTHER', 'user_id' => $other->id]);
        $this->actingAs($other);
        $this->quantity($trx, $f['source'], 5)->assertSessionHasErrors('items');
        $this->actingAs($f['user']);
        $this->post(route('kasir.pos.items.qty', [$trx, $detail->id_detail]), ['qty' => 5, 'source' => 'manual'])->assertSessionHasErrors('items');
        $detail->update(['eresep_item_id' => null]);
        $this->post(route('kasir.pos.items.qty', [$trx, $detail->id_detail]), ['qty' => 5])->assertSessionHasErrors('items');
        $this->assertSame(10, $detail->fresh()->qty);
        $this->assertDatabaseCount('pos_prescription_billing_quantities', 0);
    }

    public static function lockedStates(): array
    {
        return [['finalized'], ['paid'], ['qris']];
    }

    #[DataProvider('lockedStates')]
    public function test_locked_transactions_cannot_change_partial_billing(string $state): void
    {
        $f = $this->fixture();
        $trx = $this->select($f);
        if ($state === 'finalized') {
            $trx->forceFill(['finalized_at' => now()])->save();
        } elseif ($state === 'paid') {
            $trx->update(['status_pembayaran' => 'paid']);
        } else {
            Pembayaran::create(['id_pembayaran' => 'PAY-ACTIVE', 'id_transaksi' => $trx->id_transaksi,
                'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => $trx->total, 'order_id' => 'OLD-ORDER']);
        }
        $this->quantity($trx, $f['source'], 5)->assertStatus(409);
        $this->assertDatabaseCount('pos_prescription_billing_quantities', 0);
        $this->assertSame(10, $this->detail($trx, $f['source'])->qty);
    }

    public function test_service_attachment_uses_the_same_frozen_override(): void
    {
        $f = $this->fixture();
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-ATTACH', 'no_transaksi' => 'TRX-ATTACH',
            'id_kasir' => $f['cashier']->id_kasir, 'id_rme' => $f['rme']->id_rme,
            'id_pasien' => $f['rme']->id_pasien, 'id_dokter' => $f['rme']->id_dokter,
            'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid']);
        app(PrescriptionBillingQuantityService::class)->setQuantity($trx, $f['source']->id, 5, $f['cashier']);
        app(PosCartService::class)->attachEresep($trx, $f['rx']->id_eresep, [$f['source']->id]);
        $this->assertSame(5, $this->detail($trx, $f['source'])->qty);
        $this->assertSame(10, $f['source']->fresh()->qty);
    }

    public function test_unsupported_mapping_and_foreign_initial_selection_roll_back_without_partial_bindings(): void
    {
        $f = $this->fixture();
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $f['rme']->id_rme,
            'prescription_quantities' => [999999 => 5]])->assertSessionHasErrors('transaksi');
        $this->assertDatabaseCount('transaksi_penjualans', 0);
        $this->assertDatabaseCount('pos_prescription_billing_quantities', 0);
        $trx = $this->select($f);
        $f['mapping']->delete();
        $before = $this->detail($trx, $f['source'])->getAttributes();
        $this->quantity($trx, $f['source'], 5)->assertSessionHasErrors('items');
        $this->assertSame($before, $this->detail($trx, $f['source'])->getAttributes());
    }

    public function test_conversion_limit_uses_fixed_prescription_units_and_otc_stays_separate(): void
    {
        $f = $this->fixture(200);
        $strip = Satuan::create(['kode' => 'strip', 'nama' => 'Strip']);
        ItemUnit::create(['id_item' => $f['item']->id_item, 'satuan_id' => $strip->id, 'factor_to_base' => 10, 'is_default' => false]);
        $f['source']->update(['satuan_snapshot' => 'strip']);
        $trx = $this->select($f, [$f['source']->id => 5]);
        $detail = $this->detail($trx, $f['source']);
        $this->assertSame('strip', $detail->satuan_snapshot);
        $this->assertSame(50000, $detail->subtotal);
        $this->post(route('kasir.pos.items.unit', [$trx, $detail->id_detail]), ['satuan' => 'tablet'])->assertSessionHasErrors('items');
        $this->post(route('kasir.pos.items.add', $trx), ['id_item' => $f['item']->id_item])->assertSessionHasNoErrors();
        $this->assertSame(1, $trx->detailTransaksis()->where('source', 'manual')->where('id_item', $f['item']->id_item)->whereNull('eresep_item_id')->count());
        $this->assertSame(5, $this->detail($trx, $f['source'])->qty);
        app(TransaksiPostingService::class)->finalize($trx);
        $this->assertSame(149, $f['item']->fresh()->stok);
    }

    public function test_unchanged_initial_defaults_keep_legacy_full_import_but_cannot_enable_partial_without_mapping(): void
    {
        $f = $this->fixture();
        $f['mapping']->delete();
        $trx = $this->select($f, [$f['source']->id => 10]);
        $this->assertSame(10, $this->detail($trx, $f['source'])->qty);
        $this->assertDatabaseCount('pos_prescription_billing_quantities', 0);
        $this->quantity($trx, $f['source'], 5)->assertSessionHasErrors('items');
    }

    public function test_override_identity_is_unique_and_attachment_repairs_a_missing_partial_row(): void
    {
        $f = $this->fixture();
        $trx = $this->select($f, [$f['source']->id => 5]);
        $this->detail($trx, $f['source'])->delete();
        app(PosCartService::class)->attachEresep($trx, $f['rx']->id_eresep, [$f['source']->id]);
        $this->assertSame(5, $this->detail($trx, $f['source'])->qty);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        PosPrescriptionBillingQuantity::sole()->replicate()->save();
    }

    public static function paymentMethods(): array
    {
        return [['cash'], ['qris']];
    }

    #[DataProvider('paymentMethods')]
    public function test_payment_stock_journal_discount_and_honor_follow_actual_billing(string $method): void
    {
        $f = $this->fixture();
        $trx = $this->select($f, [$f['source']->id => 5]);
        $trx->update(['diskon' => 10]);
        Setting::set('doctor_fee_percent', 60);
        $service = app(PaymentService::class);
        if ($method === 'cash') {
            $payment = $service->payCash($trx->id_transaksi, 94500);
        } else {
            config(['midtrans.fake' => true]);
            $payment = $service->payQris($trx->id_transaksi);
            app(MidtransWebhookService::class)->handle(['order_id' => $payment->order_id,
                'gross_amount' => '94500', 'transaction_status' => 'settlement']);
        }
        $this->assertSame(94500, $payment->fresh()->gross_amount);
        $this->assertSame(95, $f['item']->fresh()->stok);
        $entries = DB::table('jurnal_entries')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(500, (int) $entries->where('kode_akun', '414')->sum('nominal'));
        $this->assertSame(54000, (int) $entries->where('kode_akun', '212')->sum('nominal'));
        $this->assertSame(5000, (int) $entries->where('kode_akun', '411')->sum('nominal'));
        $this->assertEquals($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(10, $f['source']->fresh()->qty);
    }
}
