<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\ClinicalSaleClaimService;
use App\Services\Kasir\PosCartService;
use App\Services\PaymentService;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ClinicalSaleClaimTest extends TestCase
{
    use RefreshDatabase;

    private Kasir $cashier;

    private Dokter $doctor;

    private Item $medicine;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoaSeeder::class);
        $this->cashier = Kasir::create(['id_kasir' => 'A1-K', 'user_id' => User::factory()->create(['role' => 'kasir', 'status' => 'active'])->id, 'shift_jaga' => 1]);
        $this->doctor = Dokter::create(['id_dokter' => 'A1-D', 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $this->medicine = Item::create(['id_item' => 'A1-M', 'nama_item' => 'Retail medicine', 'tipe_item' => 'obat', 'satuan' => 'tablet', 'stok' => 100, 'harga_default' => 1000, 'kode_akun_pendapatan' => '411', 'is_active' => true]);
        Item::create(['id_item' => 'JSA001', 'nama_item' => 'KONSULTASI DOKTER', 'tipe_item' => 'jasa', 'satuan' => 'layanan', 'harga_default' => 10000, 'kode_akun_pendapatan' => '412', 'is_active' => true]);
        $this->actingAs($this->cashier->user);
    }

    private function visit(): Rme
    {
        $n = ++$this->sequence;
        $p = Pasien::create(['id_pasien' => 'A1-P'.$n, 'no_rm' => 'A1-P'.$n, 'nama_pasien' => 'Patient '.$n, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);

        return Rme::create(['id_rme' => 'A1-R'.$n, 'id_pasien' => $p->id_pasien, 'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
    }

    private function draft(?Rme $rme = null): TransaksiPenjualan
    {
        $id = 'A1-T'.str_pad((string) ++$this->sequence, 4, '0', STR_PAD_LEFT);

        return TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id, 'id_kasir' => $this->cashier->id_kasir, 'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid', 'subtotal' => 0, 'total' => 0,
            'id_rme' => $rme?->id_rme, 'id_pasien' => $rme?->id_pasien, 'id_dokter' => $rme?->id_dokter]);
    }

    private function prescription(Rme $rme, int $qty = 1): EResep
    {
        $rx = EResep::create(['id_eresep' => 'A1-E'.++$this->sequence, 'id_rme' => $rme->id_rme, 'id_pasien' => $rme->id_pasien, 'tgl_eresep' => today(), 'status_eresep' => 'final', 'source' => 'internal']);
        $rx->forceFill(['status_eresep' => 'final', 'source' => 'internal'])->save();
        $rx->items()->create(['id_item' => $this->medicine->id_item, 'nama_item_snapshot' => 'Medicine', 'qty' => $qty, 'satuan_snapshot' => 'tablet']);

        return $rx;
    }

    private function select(TransaksiPenjualan $trx, Rme $rme)
    {
        return $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $rme->id_rme, 'selected_transaksi_id' => $trx->id_transaksi]);
    }

    private function retail(TransaksiPenjualan $trx, ?Item $item = null): void
    {
        $item ??= $this->medicine;
        $this->post(route('kasir.pos.items.add', $trx), ['id_item' => $item->id_item])->assertSessionHasNoErrors();
    }

    private function snapshot(): string
    {
        $tables = ['items', 'transaksi_penjualans', 'detail_transaksis', 'pembayarans', 'jurnal_entries'];

        return json_encode(array_map(fn ($t) => DB::table($t)->get()->all(), $tables));
    }

    public function test_one_draft_claims_visit_and_cancel_releases_for_another(): void
    {
        $rme = $this->visit();
        $a = $this->draft();
        $b = $this->draft();
        $this->select($a, $rme)->assertSessionHasNoErrors();
        $before = $this->snapshot();
        $this->select($b, $rme)->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(app(ClinicalSaleClaimService::class)->availableVisits(Rme::whereKey($rme->id_rme))->exists());
        $this->deleteJson(route('kasir.pos.transaksi.destroy', $a))->assertOk();
        $this->assertTrue(app(ClinicalSaleClaimService::class)->availableVisits(Rme::whereKey($rme->id_rme))->exists());
        $this->select($b, $rme)->assertSessionHasNoErrors();
        $this->assertSame($rme->id_rme, $b->fresh()->id_rme);
    }

    public function test_paid_visit_rejects_claim_import_and_legacy_sibling_payment_without_side_effects(): void
    {
        $rme = $this->visit();
        $rx = $this->prescription($rme);
        $a = $this->draft();
        $this->select($a, $rme)->assertSessionHasNoErrors();
        $b = $this->draft($rme);
        $b->update(['id_eresep' => $rx->id_eresep]);
        $this->retail($b);
        $paid = app(PaymentService::class)->payCash($a->id_transaksi, 11000);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $b), ['cash_amount' => 100000])->assertStatus(422);
        $this->postJson(route('kasir.transaksi.finalize', $b))->assertStatus(422);
        $neutral = $this->draft();
        $afterDraft = $this->snapshot();
        $this->select($neutral, $rme)->assertSessionHasErrors('transaksi');
        try {
            app(PosCartService::class)->attachEresep($neutral, $rx->id_eresep, $rx->items->modelKeys());
            $this->fail('Duplicate import accepted');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('transaksi lain', $e->getMessage());
        }
        $this->assertSame($afterDraft, $this->snapshot());
        $this->assertFalse(app(ClinicalSaleClaimService::class)->availableVisits(Rme::whereKey($rme->id_rme))->exists());
        $this->get(route('kasir.pos.index'))->assertOk()->assertViewHas('rmeVisits', fn ($rows) => ! $rows->contains('id_rme', $rme->id_rme));
        $this->assertFalse(app(ClinicalSaleClaimService::class)->availablePrescriptions(EResep::whereKey($rx->id_eresep))->exists());
        $this->assertSame($paid->id_pembayaran, app(PaymentService::class)->payCash($a->id_transaksi, 11000)->id_pembayaran);
        $this->assertSame(99, $this->medicine->fresh()->stok);
        $this->assertSame(1, Pembayaran::count());
        $this->assertNull($b->fresh()->finalized_at);
        $this->assertSame(0, $b->pembayarans()->count());
    }

    public function test_existing_siblings_choose_oldest_then_id_and_block_loser_before_payment(): void
    {
        $rme = $this->visit();
        $a = $this->draft($rme);
        $b = $this->draft($rme);
        $this->retail($a);
        $this->retail($b);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $b), ['cash_amount' => 1000])->assertStatus(422);
        $this->assertSame($before, $this->snapshot());
        $this->postJson(route('kasir.transaksi.pay-cash', $a), ['cash_amount' => 1000])->assertOk();
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $b), ['cash_amount' => 1000])->assertStatus(422);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_failed_import_rolls_back_binding_and_allows_other_visit(): void
    {
        $x = $this->visit();
        $this->prescription($x, 101);
        $y = $this->visit();
        $a = $this->draft();
        $before = $this->snapshot();
        $this->select($a, $x)->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $this->snapshot());
        $this->assertNull($a->fresh()->id_rme);
        $this->assertNull($a->fresh()->id_eresep);
        $this->assertSame(0, $a->detailTransaksis()->count());
        $this->select($a, $y)->assertSessionHasNoErrors();
        $this->assertSame($y->id_rme, $a->fresh()->id_rme);
    }

    public function test_empty_bound_draft_can_rebind_but_nonempty_cannot(): void
    {
        $x = $this->visit();
        $y = $this->visit();
        $a = $this->draft($x);
        $this->select($a, $y)->assertSessionHasNoErrors();
        $before = $this->snapshot();
        $this->select($a, $x)->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_empty_draft_with_payment_history_cannot_rebind(): void
    {
        $x = $this->visit();
        $y = $this->visit();
        $a = $this->draft($x);
        Pembayaran::create(['id_pembayaran' => 'A1-FAILED', 'id_transaksi' => $a->id_transaksi, 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'failed']);
        $before = $this->snapshot();
        $this->select($a, $y)->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_patientless_retail_succeeds_even_if_account_label_is_consultation(): void
    {
        // Account labels do not turn physical retail medicines into clinical services.
        $this->medicine->update(['kode_akun_pendapatan' => '412']);
        $trx = $this->draft();
        $this->retail($trx);
        $this->postJson(route('kasir.transaksi.pay-cash', $trx), ['cash_amount' => 2000])->assertOk()->assertJsonPath('total', 1000);
        $this->assertNull($trx->fresh()->id_rme);
        $this->assertNull($trx->fresh()->id_pasien);
        $this->assertSame(99, $this->medicine->fresh()->stok);
        $this->assertSame(1000, (int) DB::table('jurnal_entries')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(1000, (int) DB::table('jurnal_entries')->where('posisi_dr_cr', 'K')->sum('nominal'));
    }

    public static function clinicalTypes(): array
    {
        return [['consultation', '412'], ['treatment', '418'], ['lab', '413']];
    }

    #[DataProvider('clinicalTypes')]
    public function test_patientless_clinical_service_rejected(string $type, string $account): void
    {
        $item = Item::create(['id_item' => 'A1-S', 'nama_item' => $type, 'tipe_item' => 'jasa', 'harga_default' => 1000, 'kode_akun_pendapatan' => $account, 'is_active' => true]);
        $trx = $this->draft();
        $this->post(route('kasir.pos.items.add', $trx), ['id_item' => $item->id_item])->assertSessionHasErrors('items');
        // A pre-R2 draft must still fail payment validation independently of the picker.
        $trx->detailTransaksis()->create(['id_item' => $item->id_item, 'source' => 'manual', 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => $account]);
        $trx->update(['subtotal' => 1000, 'total' => 1000]);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $trx), ['cash_amount' => 1000])->assertStatus(422)->assertJsonPath('message', 'Transaksi layanan klinis harus memiliki pasien dan dokter yang merawat serta RME yang sesuai.');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_detached_prescription_content_and_mismatched_patient_cannot_finalize(): void
    {
        $x = $this->visit();
        $rx = $this->prescription($x);
        $trx = $this->draft();
        $this->retail($trx);
        $trx->detailTransaksis()->first()->update(['source' => 'eresep', 'eresep_item_id' => $rx->items->first()->id]);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $trx), ['cash_amount' => 1000])->assertStatus(422);
        $this->assertSame($before, $this->snapshot());
        $y = $this->visit();
        $trx->update(['id_rme' => $x->id_rme, 'id_eresep' => $rx->id_eresep, 'id_dokter' => $x->id_dokter, 'id_pasien' => $y->id_pasien]);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $trx), ['cash_amount' => 1000])->assertStatus(422);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_legacy_qris_sibling_cannot_complete_after_another_transaction_paid(): void
    {
        $rme = $this->visit();
        $a = $this->draft($rme);
        $b = $this->draft($rme);
        $this->retail($a);
        $this->retail($b);
        app(PaymentService::class)->payCash($a->id_transaksi, 1000);
        // Previously-created provider attempt: it must not bypass the current visit owner.
        $pending = Pembayaran::create([
            'id_pembayaran' => 'A1-QRIS', 'id_transaksi' => $b->id_transaksi,
            'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid',
            'order_id' => 'A1-ORDER', 'gross_amount' => 1000,
        ]);
        $payload = ['order_id' => 'A1-ORDER', 'transaction_status' => 'settlement', 'gross_amount' => '1000', 'payment_type' => 'qris'];
        $before = $this->snapshot();
        foreach ([
            fn () => app(\App\Services\MidtransWebhookService::class)->handle($payload),
            fn () => app(PaymentService::class)->handleMidtransSettlement($pending, $payload),
        ] as $complete) {
            try {
                $complete();
                $this->fail('Sibling settlement accepted.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('transaksi lain', $e->getMessage());
            }
            $this->assertSame($before, $this->snapshot());
        }
        $this->assertNull($b->fresh()->invoiceNumber());
        $this->assertNull($b->fresh()->finalized_at);
    }

    public function test_foreign_doctor_and_rme_service_provenance_cannot_be_detached(): void
    {
        $rme = $this->visit();
        $otherDoctor = Dokter::create(['id_dokter' => 'A1-OTHER', 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $trx = $this->draft($rme);
        $this->retail($trx);
        $trx->update(['id_dokter' => $otherDoctor->id_dokter]);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $trx), ['cash_amount' => 1000])->assertStatus(422);
        $this->assertSame($before, $this->snapshot());

        $service = $rme->layanan()->create(['id_item' => 'JSA001', 'nama_layanan' => 'Consultation', 'jenis_layanan' => 'konsultasi', 'qty' => 1, 'tarif' => 1000]);
        $trx->update(['id_rme' => null, 'id_pasien' => null, 'id_dokter' => null]);
        // Even a physical medicine row cannot hide an RME service source.
        $trx->detailTransaksis()->first()->update(['rme_layanan_id' => $service->id]);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $trx), ['cash_amount' => 1000])->assertStatus(422);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rx_only_legacy_header_reserves_its_rme_and_payment_row_is_authoritative(): void
    {
        $x = $this->visit();
        $rx = $this->prescription($x);
        $a = $this->draft();
        $a->update(['id_eresep' => $rx->id_eresep]);
        Pembayaran::create(['id_pembayaran' => 'A1-PAID', 'id_transaksi' => $a->id_transaksi, 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer']);
        $b = $this->draft($x);
        $this->retail($b);
        $before = $this->snapshot();
        $this->postJson(route('kasir.transaksi.pay-cash', $b), ['cash_amount' => 1000])->assertStatus(422);
        $this->deleteJson(route('kasir.pos.transaksi.destroy', $a))->assertStatus(409);
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(app(ClinicalSaleClaimService::class)->availableVisits(Rme::whereKey($x->id_rme))->exists());
    }
}
