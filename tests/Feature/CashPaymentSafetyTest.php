<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\Item;
use App\Models\JurnalEntry;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CashPaymentSafetyTest extends TestCase
{
    use RefreshDatabase;

    private TransaksiPenjualan $trx;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        (new CoaSeeder)->run();
        Setting::set('doctor_fee_percent', 60);
        $this->cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $kasir = Kasir::create(['id_kasir' => 'KS-CASH', 'user_id' => $this->cashier->id, 'shift_jaga' => 1]);
        $doctor = Dokter::create(['id_dokter' => 'DR-CASH', 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $patient = Pasien::create(['id_pasien' => 'PS-CASH', 'nama_pasien' => 'Patient', 'no_rm' => 'RM-CASH', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $rme = Rme::create(['id_rme' => 'RME-CASH', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
        $this->trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-CASH', 'no_transaksi' => 'TRX-CASH', 'id_kasir' => $kasir->id_kasir,
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'id_rme' => $rme->id_rme,
            'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid', 'subtotal' => 292338, 'total' => 292338]);
        foreach (['JSA001' => ['jasa', '412', 200000], 'OBT-CASH' => ['obat', '411', 92338]] as $id => [$type, $account, $amount]) {
            Item::create(['id_item' => $id, 'nama_item' => $id, 'tipe_item' => $type, 'harga_default' => $amount, 'satuan' => 'unit', 'stok' => 10, 'kode_akun_pendapatan' => $account, 'is_active' => true]);
            DetailTransaksi::create(['id_transaksi' => $this->trx->id_transaksi, 'id_item' => $id, 'nama_item_snapshot' => $id,
                'satuan_snapshot' => 'unit', 'qty' => 1, 'harga_satuan' => $amount, 'subtotal' => $amount, 'kode_akun_pendapatan' => $account, 'source' => 'manual']);
        }
        $this->actingAs($this->cashier);
    }

    #[DataProvider('invalidTender')]
    public function test_invalid_or_insufficient_tender_has_no_side_effects(array $payload): void
    {
        $before = $this->snapshot();
        $this->postJson($this->url(), $payload)->assertUnprocessable()->assertJsonValidationErrors('cash_amount');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('unpaid', $this->trx->fresh()->status_pembayaran);
        $this->assertNull($this->trx->fresh()->finalized_at);
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public static function invalidTender(): array
    {
        return array_map(fn ($payload) => [$payload], [[], ['cash_amount' => ''], ['cash_amount' => null], ['cash_amount' => 'Rp 300.000'],
            ['cash_amount' => '300.000'], ['cash_amount' => '3e5'], ['cash_amount' => 300000.5], ['cash_amount' => -1],
            ['cash_amount' => true], ['cash_amount' => []], ['cash_amount' => '999999999999999999999999'],
            ['cash_amount' => 0], ['cash_amount' => 1], ['cash_amount' => 292337]]);
    }

    public function test_service_itself_rejects_insufficient_tender_before_finalization(): void
    {
        $before = $this->snapshot();
        try {
            app(PaymentService::class)->payCash($this->trx->id_transaksi, 292337);
            $this->fail('Insufficient tender accepted');
        } catch (ValidationException $exception) {
            $this->assertSame('Jumlah uang yang dibayar kurang dari total transaksi.', $exception->errors()['cash_amount'][0]);
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('validTender')]
    public function test_exact_and_excess_tender_post_only_the_authoritative_total(int $amount, int $change): void
    {
        // Client/stale stored totals cannot select the paid amount.
        $this->trx->update(['total' => 1]);
        $this->postJson($this->url(), ['cash_amount' => $amount, 'total' => 1])->assertOk()
            ->assertJsonPath('success', true)->assertJsonPath('cash_amount', $amount)
            ->assertJsonPath('total', 292338)->assertJsonPath('change', $change);
        $payment = Pembayaran::sole();
        $this->assertSame(292338, $payment->gross_amount);
        $this->assertSame(292338, $payment->net_amount);
        $this->assertSame(0, $payment->fee_mdr);
        $this->assertSame('paid', $this->trx->fresh()->status_pembayaran);
        $journals = JurnalEntry::where('ref_type', 'payment')->get();
        $this->assertSame(292338, (int) $journals->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(292338, (int) $journals->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(292338, (int) $journals->where('kode_akun', '111')->sum('nominal'));
        $this->assertSame(120000, (int) $journals->where('kode_akun', '212')->sum('nominal'));
        $this->assertCount(1, $journals->where('kode_akun', '212'));
        $before = $this->snapshot();
        // A replay acknowledges the existing cash payment; it cannot collect/post again.
        $this->postJson($this->url(), ['cash_amount' => $amount])->assertOk()
            ->assertJsonPath('pembayaran.id_pembayaran', $payment->id_pembayaran);
        $this->assertSame($before, $this->snapshot());
    }

    public static function validTender(): array
    {
        return [[292338, 0], [300000, 7662]];
    }

    #[DataProvider('activeStates')]
    public function test_any_active_qris_attempt_blocks_cash_without_changing_history(string $state): void
    {
        $old = $this->attempt($state, 'OLD');
        $old->update(['created_at' => now()->subDay()]);
        $this->attempt('failed', 'NEW'); // The latest attempt must not hide an older active one.
        $before = $this->snapshot();
        $this->postJson($this->url(), ['cash_amount' => 300000])->assertConflict()
            ->assertJsonPath('message', 'Pembayaran QRIS masih aktif. Cek status QRIS terlebih dahulu sebelum memilih pembayaran tunai.');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('qris', $old->fresh()->metode_pembayaran);
        $this->assertSame('ORDER-OLD', $old->fresh()->order_id);
        $this->assertSame('TOKEN-OLD', $old->fresh()->snap_token);
        $this->assertSame($state, $old->fresh()->status_pembayaran);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $this->assertSame(0, Pembayaran::where('metode_pembayaran', 'cash')->count());
    }

    public static function activeStates(): array
    {
        return array_map(fn ($state) => [$state], ['unpaid', 'pending', 'created', 'authorize', ' PENDING ']);
    }

    #[DataProvider('terminalStates')]
    public function test_terminal_qris_is_preserved_and_cash_gets_a_separate_row(string $state): void
    {
        $old = $this->attempt($state, 'OLD');
        $before = $old->fresh()->getAttributes();
        $this->postJson($this->url(), ['cash_amount' => 300000])->assertOk();
        $this->assertSame($before, $old->fresh()->getAttributes());
        $cash = Pembayaran::where('metode_pembayaran', 'cash')->sole();
        $this->assertNotSame($old->id_pembayaran, $cash->id_pembayaran);
        $this->assertNull($cash->order_id);
        $this->assertSame(292338, $cash->gross_amount);
        $this->assertDatabaseCount('pembayarans', 2);
        $journals = JurnalEntry::get()->toArray();
        try {
            app(MidtransWebhookService::class)->handle(['order_id' => $old->order_id, 'transaction_status' => 'settlement', 'gross_amount' => '292338']);
            $this->fail('Late QRIS success must conflict after cash succeeds');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $this->assertSame($journals, JurnalEntry::get()->toArray());
            $this->assertSame($before, $old->fresh()->getAttributes());
        }
    }

    public static function terminalStates(): array
    {
        return array_map(fn ($state) => [$state], ['expired', 'failed', 'cancel', 'deny', 'failure']);
    }

    public function test_successful_qris_prevents_an_additional_cash_payment(): void
    {
        $old = $this->attempt('paid_by_customer', 'PAID');
        $this->trx->update(['status_pembayaran' => 'paid', 'finalized_at' => now()]);
        $before = $this->snapshot();
        $this->postJson($this->url(), ['cash_amount' => 300000])->assertConflict();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('ORDER-PAID', $old->fresh()->order_id);
    }

    private function attempt(string $status, string $suffix): Pembayaran
    {
        $legacy = ! in_array($status, ['unpaid', 'failed', 'expired', 'paid_by_customer', 'settled_to_bank'], true);
        if ($legacy) DB::statement('PRAGMA ignore_check_constraints = ON');
        try {
            return Pembayaran::create(['id_pembayaran' => 'PAY-'.$suffix, 'id_transaksi' => $this->trx->id_transaksi,
                'metode_pembayaran' => 'qris', 'status_pembayaran' => $status, 'order_id' => 'ORDER-'.$suffix,
                'snap_token' => 'TOKEN-'.$suffix, 'gross_amount' => 292338]);
        } finally {
            if ($legacy) DB::statement('PRAGMA ignore_check_constraints = OFF');
        }
    }

    private function snapshot(): array
    {
        return [$this->trx->fresh()->getAttributes(), Pembayaran::orderBy('id_pembayaran')->get()->toArray(),
            JurnalEntry::orderBy('id')->get()->toArray(), Item::orderBy('id_item')->get()->toArray()];
    }

    private function url(): string
    {
        return route('kasir.transaksi.pay-cash', $this->trx->id_transaksi);
    }
}
