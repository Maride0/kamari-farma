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
use App\Services\MidtransHttpClient;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class QrisRetrySafetyTest extends TestCase
{
    use RefreshDatabase;

    private TransaksiPenjualan $trx;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['midtrans.server_key' => 'test-server', 'midtrans.fake' => false]);
        (new CoaSeeder)->run();
        Setting::set('doctor_fee_percent', '60');
        Setting::set('qris_mdr_percent', '0.007');
        $this->cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $kasir = Kasir::create(['id_kasir' => 'KS-SAFE', 'user_id' => $this->cashier->id, 'shift_jaga' => 1]);
        $doctor = Dokter::create(['id_dokter' => 'DR-SAFE', 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $patient = Pasien::create(['id_pasien' => 'PS-SAFE', 'nama_pasien' => 'Patient', 'no_rm' => 'RM-SAFE', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $rme = Rme::create(['id_rme' => 'RME-SAFE', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => Rme::STATUS_FINAL]);
        $this->trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-SAFE', 'no_transaksi' => 'TRX-SAFE', 'id_kasir' => $kasir->id_kasir,
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'id_rme' => $rme->id_rme,
            'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid', 'subtotal' => 2000, 'total' => 2000]);
        Item::create(['id_item' => 'JSA001', 'nama_item' => 'KONSULTASI DOKTER', 'tipe_item' => 'jasa', 'harga_default' => 2000, 'kode_akun_pendapatan' => '412', 'is_active' => true]);
        DetailTransaksi::create(['id_transaksi' => $this->trx->id_transaksi, 'id_item' => 'JSA001', 'nama_item_snapshot' => 'KONSULTASI DOKTER',
            'qty' => 1, 'harga_satuan' => 2000, 'subtotal' => 2000, 'kode_akun_pendapatan' => '412', 'source' => 'manual']);
    }

    #[DataProvider('activeStates')]
    public function test_pending_reset_is_rejected_and_creation_only_reuses_usable_same_order(string $status, bool $token): void
    {
        $old = $this->attempt($status, 'A', $token ? 'old-token' : null);
        $before = $this->snapshot();
        $this->actingAs($this->cashier)->postJson(route('kasir.pos.transaksi.reset-payment', $this->trx->id_transaksi))
            ->assertStatus(409)->assertJsonPath('message', 'Pembayaran tidak dapat di-reset. Gunakan Cek Status QRIS untuk pembayaran yang masih diproses.');
        $fake = \Mockery::mock(MidtransHttpClient::class);
        $fake->shouldNotReceive('createSnapTransaction');
        $fake->shouldNotReceive('getTransactionStatus');
        $this->app->instance(MidtransHttpClient::class, $fake);
        $response = $this->postJson(route('kasir.transaksi.pay-qris', $this->trx->id_transaksi));
        if ($token) {
            $response->assertOk()->assertJsonPath('order_id', $old->order_id)->assertJsonPath('pembayaran.id_pembayaran', $old->id_pembayaran);
        } else {
            $response->assertStatus(422)->assertJsonPath('message', 'QRIS masih menunggu konfirmasi. Gunakan Cek Status QRIS; QRIS baru belum dapat dibuat.');
        }
        $this->assertSame($before, $this->snapshot());
        $html = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->getContent();
        $this->assertStringContainsString('Cek Status QRIS', $html);
        $this->assertStringNotContainsString('Reset Pembayaran', $html);
        $this->assertStringNotContainsString('data-qris-action="retry"', $html);
        $this->assertSame($token, str_contains($html, 'data-qris-action="continue"'));
    }

    public static function activeStates(): array
    {
        $cases = [];
        foreach (Pembayaran::QRIS_IN_PROGRESS as $state) {
            $cases[] = [$state, true];
            $cases[] = [$state, false];
        }

        return $cases;
    }

    #[DataProvider('terminalStates')]
    public function test_terminal_retry_verifies_remote_failure_preserves_old_row_and_posts_only_after_success(string $state): void
    {
        $old = $this->attempt($state, 'A', null);
        $before = $old->fresh()->toJson();
        $this->fakeRemote($old, $state === 'expired' ? 'expire' : 'deny');
        $this->actingAs($this->cashier)->postJson(route('kasir.pos.transaksi.reset-payment', $this->trx->id_transaksi))->assertOk();
        $this->assertSame($before, $old->fresh()->toJson());
        $new = app(PaymentService::class)->payQris($this->trx->id_transaksi);
        $this->assertNotSame($old->id_pembayaran, $new->id_pembayaran);
        $this->assertNotSame($old->order_id, $new->order_id);
        $this->assertSame($before, $old->fresh()->toJson());
        $this->assertDatabaseCount('pembayarans', 2);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $html = $this->actingAs($this->cashier)->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->getContent();
        $this->assertStringNotContainsString('data-qris-action="retry"', $html);
        $this->settle($new);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $new->id_pembayaran)->get();
        $this->assertSame(1200, $entries->where('kode_akun', '212')->sum('nominal'));
        $this->assertSame(800, $entries->where('kode_akun', '412')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '521')->count());
        $this->assertSame(2000, $entries->where('kode_akun', '113')->sum('nominal'));
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $after = $this->snapshot();
        $this->settle($new);
        $this->assertSame($after, $this->snapshot());
        $html = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->getContent();
        $this->assertStringNotContainsString('data-qris-action="retry"', $html);
        $this->assertStringNotContainsString('Reset Pembayaran', $html);
    }

    public static function terminalStates(): array
    {
        return [['expired'], ['failed']];
    }

    #[DataProvider('terminalStates')]
    public function test_terminal_ui_offers_new_qris_without_reset_step(string $state): void
    {
        $this->attempt($state, 'A', null);
        $html = $this->actingAs($this->cashier)->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->getContent();
        $this->assertStringContainsString('data-qris-action="retry"', $html);
        $this->assertStringContainsString('Buat QRIS baru', $html);
        $this->assertStringNotContainsString('Reset Pembayaran', $html);
    }

    #[DataProvider('uncertainRemote')]
    public function test_legacy_expired_attempt_does_not_allow_replacement_without_verified_remote_terminal_state(array $remote, int $http): void
    {
        $old = $this->attempt('expired', 'A', null);
        $before = $this->snapshot();
        Http::fake(['*' => Http::response($remote, $http)]);
        try {
            app(PaymentService::class)->payQris($this->trx->id_transaksi);
            $this->fail('Unverified replacement accepted');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('ORDER-A', $old->fresh()->order_id);
    }

    public static function uncertainRemote(): array
    {
        return [
            [['order_id' => 'ORDER-A', 'gross_amount' => '2000', 'transaction_status' => 'pending'], 200],
            [['order_id' => 'WRONG', 'gross_amount' => '2000', 'transaction_status' => 'expire'], 200],
            [['order_id' => 'ORDER-A', 'gross_amount' => '2001', 'transaction_status' => 'expire'], 200],
            [['order_id' => 'ORDER-A', 'gross_amount' => '2000', 'transaction_status' => 'capture', 'fraud_status' => 'challenge'], 200],
            [['message' => 'Not found'], 404],
        ];
    }

    public function test_remote_paid_legacy_reset_is_reconciled_instead_of_creating_replacement(): void
    {
        $old = $this->attempt('expired', 'A', null);
        $this->fakeRemote($old, 'settlement');
        $response = $this->actingAs($this->cashier)->postJson(route('kasir.transaksi.pay-qris', $this->trx->id_transaksi))->assertOk();
        $response->assertJsonPath('transaksi_status', 'paid')->assertJsonPath('pembayaran.id_pembayaran', $old->id_pembayaran);
        $this->assertDatabaseCount('pembayarans', 1);
        $this->assertSame('ORDER-A', $old->fresh()->order_id);
        $this->assertSame('paid_by_customer', $old->fresh()->status_pembayaran);
        Http::assertSentCount(1); // Status only; no Snap creation.
    }

    #[DataProvider('regressions')]
    public function test_late_non_success_never_reactivates_terminal_attempt(string $state, string $remote): void
    {
        $old = $this->attempt($state, 'A', null);
        $before = $this->snapshot();
        app(MidtransWebhookService::class)->handle(['order_id' => $old->order_id, 'gross_amount' => '2000',
            'transaction_status' => $remote, 'fraud_status' => 'challenge', 'transaction_id' => 'late-id']);
        $this->assertSame($before, $this->snapshot());
    }

    public static function regressions(): array
    {
        $cases = [];
        foreach (['expired', 'failed'] as $state) {
            foreach (['pending', 'expire', 'deny', 'cancel', 'failure', 'capture'] as $remote) {
                $cases[] = [$state, $remote];
            }
        }

        return $cases;
    }

    #[DataProvider('terminalStates')]
    public function test_valid_late_original_success_is_accepted_once(string $state): void
    {
        $old = $this->attempt($state, 'A', null);
        $this->settle($old);
        $this->assertSame('paid', $this->trx->fresh()->status_pembayaran);
        $this->assertSame('paid_by_customer', $old->fresh()->status_pembayaran);
        $before = $this->snapshot();
        $this->settle($old);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, JurnalEntry::where('kode_akun', '212')->where('posisi_dr_cr', 'K')->count());
    }

    public function test_late_success_conflict_is_controlled_without_duplicate_accounting_or_success_rows(): void
    {
        $old = $this->attempt('expired', 'A', null);
        $new = $this->attempt('unpaid', 'B', 'new-token');
        $this->settle($new);
        $before = $this->snapshot();
        $payload = ['order_id' => $old->order_id, 'gross_amount' => '2000.00', 'transaction_status' => 'settlement', 'status_code' => '200'];
        $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'test-server');
        $this->postJson(route('midtrans.webhook'), $payload)->assertStatus(409)->assertJsonPath('ok', false);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, Pembayaran::where('status_pembayaran', 'paid_by_customer')->count());
        $this->assertSame(1, JurnalEntry::where('kode_akun', '212')->count());
    }

    public function test_an_older_active_order_cannot_be_hidden_by_a_newer_terminal_attempt(): void
    {
        $this->attempt('unpaid', 'A', null);
        $this->travel(1)->seconds();
        $this->attempt('expired', 'B', null);
        $before = $this->snapshot();
        try {
            app(PaymentService::class)->payQris($this->trx->id_transaksi);
            $this->fail('Older active order ignored');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cek Status QRIS', $e->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_missing_historical_order_never_repurposes_a_tokenless_row(): void
    {
        $old = $this->attempt('expired', 'A', null);
        $old->update(['order_id' => null]);
        $before = $this->snapshot();
        try {
            app(PaymentService::class)->payQris($this->trx->id_transaksi);
            $this->fail('Missing order ignored');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Order ID', $e->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_pending_recovery_and_terminal_legacy_recovery_are_idempotent(): void
    {
        $old = $this->attempt('unpaid', 'A', 'token');
        $this->fakeRemote($old, 'pending');
        app(PaymentService::class)->syncQrisStatus($this->trx->id_transaksi);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $this->fakeRemote($old, 'expire');
        app(PaymentService::class)->syncQrisStatus($this->trx->id_transaksi);
        $this->assertSame('expired', $old->fresh()->status_pembayaran);
        $this->fakeRemote($old, 'settlement');
        app(PaymentService::class)->syncQrisStatus($this->trx->id_transaksi);
        $before = $this->snapshot();
        app(PaymentService::class)->syncQrisStatus($this->trx->id_transaksi);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_frontend_qris_actions_display_backend_errors_without_reloading(): void
    {
        $this->attempt('unpaid', 'A', 'token');
        $html = $this->actingAs($this->cashier)->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->getContent();
        preg_match('/const requestQris = \(\) => \{.*?(?=\s+qrisPayButton\?\.addEventListener)/s', $html, $creation);
        preg_match('/const syncQrisStatus = \(\) => \{.*?(?=\s+openProduct\?\.addEventListener)/s', $html, $recovery);
        $this->assertNotEmpty($creation);
        $this->assertNotEmpty($recovery);
        $node = (new \Symfony\Component\Process\ExecutableFinder)->find('node');
        $this->assertNotNull($node, 'Node is required to execute QRIS frontend error-handling coverage.');
        $script = 'const actions = '.json_encode($creation[0]."\n".$recovery[0]).";\n".<<<'JS'
const assert = require('node:assert/strict');
let messages = [], reloads = 0;
let qrisSubmitting = false;
const selectedId = 'TRX-SAFE', paymentDisabled = false, csrfToken = 'csrf';
const qrisStatusButton = {disabled: false};
const qrisPayButton = {disabled: false};
const showQrisMessage = message => messages.push(message);
const window = {location: {href: '', reload: () => reloads++}};
const fetch = async () => ({ok: false, status: 409, json: async () => ({message: 'Pembayaran masih diproses.'})});
eval(actions + '\n globalThis.runCreation = requestQris; globalThis.runRecovery = syncQrisStatus;');
(async () => {
    for (const action of [globalThis.runCreation, globalThis.runRecovery]) {
        messages = [];
        action();
        await new Promise(setImmediate);
        assert.equal(messages.at(-1), 'Pembayaran masih diproses.');
        assert.equal(reloads, 0);
        assert.equal(window.location.href, '');
    }
    assert.equal(qrisStatusButton.disabled, false);
})().catch(e => { console.error(e); process.exitCode = 1; });
JS;
        $process = new \Symfony\Component\Process\Process([$node, '-e', $script]);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }

    private function attempt(string $state, string $suffix, ?string $token): Pembayaran
    {
        // Simulate legacy/raw aliases without changing the production enum.
        $legacy = ! in_array($state, ['unpaid', 'expired', 'failed', 'paid_by_customer', 'settled_to_bank'], true);
        if ($legacy) {
            DB::statement('PRAGMA ignore_check_constraints = ON');
        }
        try {
            return Pembayaran::create(['id_pembayaran' => 'PAY-'.$suffix, 'id_transaksi' => $this->trx->id_transaksi,
                'metode_pembayaran' => 'qris', 'status_pembayaran' => $state, 'gross_amount' => 2000,
                'order_id' => 'ORDER-'.$suffix, 'snap_token' => $token]);
        } finally {
            if ($legacy) {
                DB::statement('PRAGMA ignore_check_constraints = OFF');
            }
        }
    }

    private function fakeRemote(Pembayaran $old, string $state): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($old, $state) {
            return str_contains($request->url(), '/status')
                ? Http::response(['order_id' => $old->order_id, 'gross_amount' => '2000', 'transaction_status' => $state], 200)
                : Http::response(['token' => 'replacement-token'], 201);
        });
    }

    private function settle(Pembayaran $payment): void
    {
        app(MidtransWebhookService::class)->handle(['order_id' => $payment->order_id, 'gross_amount' => '2000', 'transaction_status' => 'settlement']);
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['transaksi_penjualans', 'pembayarans', 'jurnal_entries', 'detail_transaksis'] as $table) {
            $result[$table] = DB::table($table)->orderByRaw('1')->get()->toJson();
        }

        return $result;
    }
}
