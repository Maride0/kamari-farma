<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\MidtransHttpClient;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PosPaymentStateTest extends TestCase
{
    use RefreshDatabase;

    private TransaksiPenjualan $transaction;

    private DetailTransaksi $detail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-09 12:00:00', 'Asia/Jakarta'));
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']));
        $cashier = Kasir::create(['id_kasir' => 'KS-STATE', 'user_id' => auth()->id(), 'shift_jaga' => 1]);
        foreach (['111' => ['Kas', 'aset'], '112' => ['Bank', 'aset'], '113' => ['Dana QRIS dalam Settlement', 'aset'],
            '212' => ['Utang Jasa Dokter', 'kewajiban'], '411' => ['Penjualan Obat', 'pendapatan'],
            '412' => ['Pendapatan Jasa Konsultasi', 'pendapatan'], '414' => ['Potongan Penjualan', 'pendapatan'],
            '521' => ['Beban MDR QRIS', 'beban']] as $code => [$label, $type]) {
            DB::table('coas')->updateOrInsert(['kode_akun' => (string) $code], ['nama_akun' => $label, 'tipe' => $type]);
        }
        Item::create(['id_item' => 'MED-STATE', 'nama_item' => 'Obat uji', 'tipe_item' => 'obat', 'harga_default' => 1000,
            'satuan' => 'tablet', 'stok' => 100, 'kode_akun_pendapatan' => '411', 'is_active' => true]);
        $this->transaction = TransaksiPenjualan::create(['id_transaksi' => 'TRX-STATE', 'no_transaksi' => 'TRX-STATE',
            'id_kasir' => $cashier->id_kasir, 'tgl_transaksi' => today(), 'subtotal' => 2000, 'total' => 2000, 'status_pembayaran' => 'unpaid']);
        $this->detail = DetailTransaksi::create(['id_transaksi' => $this->transaction->id_transaksi, 'id_item' => 'MED-STATE',
            'nama_item_snapshot' => 'Obat uji', 'satuan_snapshot' => 'tablet', 'qty' => 2, 'harga_satuan' => 1000,
            'subtotal' => 2000, 'kode_akun_pendapatan' => '411', 'source' => 'manual']);
    }

    public static function successfulStates(): array
    {
        return [
            ['cash', 'paid_by_customer'], ['qris', 'paid_by_customer'], ['qris', 'settled_to_bank'],
            ['cash', 'paid'], ['qris', 'settlement'], ['qris', 'capture'],
        ];
    }

    #[DataProvider('successfulStates')]
    public function test_any_success_excludes_a_stale_unpaid_transaction_even_with_a_newer_failed_attempt(string $method, string $status): void
    {
        $this->attempt($method, $status, 'SUCCESS', '2026-11-09 10:00:00', true);
        $this->attempt('qris', 'failed', 'NEWER', '2026-11-09 10:01:00');
        $before = $this->snapshot();
        $response = $this->pos()->assertOk();
        $this->assertFalse($response->viewData('transactions')->contains('id_transaksi', $this->transaction->id_transaksi));
        $this->assertTrue($response->viewData('hasSuccessfulPayment'));
        $this->assertTrue($response->viewData('paymentDisabled'));
        $this->assertTrue($response->viewData('isLocked'));
        $this->assertDisabled($response->getContent(), '//*[@data-open-payment]');
        $this->assertDisabled($response->getContent(), '//*[@data-cart-control="quantity"]');
        $this->assertSame('unpaid', $this->transaction->fresh()->status_pembayaran);
        $fake = \Mockery::mock(MidtransHttpClient::class);
        $fake->shouldNotReceive('createSnapTransaction');
        $fake->shouldNotReceive('getTransactionStatus');
        $this->app->instance(MidtransHttpClient::class, $fake);
        $this->postJson(route('kasir.transaksi.pay-qris', $this->transaction->id_transaksi))->assertUnprocessable();
        $this->postJson(route('kasir.pos.items.qty', [$this->transaction->id_transaksi, $this->detail->id_detail]), ['qty' => 3])->assertConflict();
        $this->assertSame($before, $this->snapshot());
    }

    public static function paymentStates(): array
    {
        return [['unpaid', true], ['pending', true], ['expired', false], ['failed', false]];
    }

    #[DataProvider('paymentStates')]
    public function test_finalized_unpaid_keeps_payment_recovery_available_and_cart_locked(string $status, bool $pending): void
    {
        $this->transaction->forceFill(['finalized_at' => now()])->save();
        $this->attempt('qris', $status, 'ATTEMPT');
        $before = $this->snapshot();
        $response = $this->pos()->assertOk();
        $this->assertTrue($response->viewData('transactions')->contains('id_transaksi', $this->transaction->id_transaksi));
        $this->assertFalse($response->viewData('hasSuccessfulPayment'));
        $this->assertFalse($response->viewData('paymentDisabled'));
        $this->assertSame($pending, $response->viewData('qrisFlags')['is_in_progress']);
        $this->assertDisabled($response->getContent(), '//*[@data-cart-control="quantity"]');
        $this->assertDisabled($response->getContent(), '//*[@data-cart-control="remove-item"]');
        $this->assertDisabled($response->getContent(), '//*[@data-cart-control="discount-input"]');
        $this->assertDisabled($response->getContent(), '//*[@data-payment-control="cash-submit"]', $pending);
        $response->assertSee($pending ? 'Lanjutkan / Cek QRIS' : 'Buat QRIS baru')->assertSee('Menunggu pembayaran');
        foreach ([['kasir.pos.items.qty', [$this->transaction->id_transaksi, $this->detail->id_detail], ['qty' => 3], 409],
            ['kasir.pos.items.remove', [$this->transaction->id_transaksi, $this->detail->id_detail], [], 409],
            ['kasir.pos.items.add', [$this->transaction->id_transaksi], ['id_item' => 'MED-STATE'], 409]] as [$route, $parameters, $payload, $statusCode]) {
            $this->postJson(route($route, $parameters), $payload)->assertStatus($statusCode);
        }
        $this->post(route('kasir.pos.transaksi.discount', $this->transaction->id_transaksi), ['discount_percent' => 10])->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_paid_redirect_cannot_claim_an_unconfirmed_qris_attempt_is_paid(): void
    {
        $this->transaction->forceFill(['finalized_at' => now()])->save();
        $this->attempt('qris', 'unpaid', 'PENDING');
        $response = $this->get(route('kasir.pos.index', ['paid' => $this->transaction->id_transaksi]))->assertOk();
        $this->assertFalse($response->viewData('isPaidScreen'));
        $this->assertNull($response->viewData('paidTransaksi'));
        $response->assertDontSee('sudah lunas.')->assertSee('Cek Status QRIS');
    }

    public function test_cash_success_disappears_from_drafts_and_repeated_submission_reuses_payment_and_journal(): void
    {
        $payment = app(PaymentService::class)->payCash($this->transaction->id_transaksi, 2000);
        $before = $this->snapshot();
        $again = app(PaymentService::class)->payCash($this->transaction->id_transaksi, 2000);
        $this->assertSame($payment->id_pembayaran, $again->id_pembayaran);
        $response = $this->pos()->assertOk();
        $this->assertFalse($response->viewData('transactions')->contains('id_transaksi', $this->transaction->id_transaksi));
        $this->assertTrue($response->viewData('paymentDisabled'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_pending_qris_reuses_the_existing_order_and_blocks_cash_without_calling_midtrans(): void
    {
        $this->transaction->forceFill(['finalized_at' => now()])->save();
        $payment = $this->attempt('qris', 'unpaid', 'PENDING');
        $before = $this->snapshot();
        $fake = \Mockery::mock(MidtransHttpClient::class);
        $fake->shouldNotReceive('createSnapTransaction');
        $fake->shouldNotReceive('getTransactionStatus');
        $this->app->instance(MidtransHttpClient::class, $fake);
        $this->assertSame($payment->id_pembayaran, app(PaymentService::class)->payQris($this->transaction->id_transaksi)->id_pembayaran);
        $this->postJson(route('kasir.transaksi.pay-cash', $this->transaction->id_transaksi), ['cash_amount' => 2000])->assertConflict();
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('recoveryPaths')]
    public function test_verified_qris_success_from_webhook_or_status_recovery_exits_drafts(string $path): void
    {
        $this->transaction->forceFill(['finalized_at' => now()])->save();
        $payment = $this->attempt('qris', 'unpaid', 'PENDING');
        $payload = ['order_id' => $payment->order_id, 'gross_amount' => '2000', 'transaction_status' => 'settlement'];
        if ($path === 'webhook') {
            app(MidtransWebhookService::class)->handle($payload);
        } else {
            $fake = \Mockery::mock(MidtransHttpClient::class);
            $fake->shouldReceive('getTransactionStatus')->once()->with($payment->order_id)->andReturn($payload);
            $fake->shouldNotReceive('createSnapTransaction');
            $this->app->instance(MidtransHttpClient::class, $fake);
            app(PaymentService::class)->syncQrisStatus($this->transaction->id_transaksi);
        }
        $before = $this->snapshot();
        $this->assertSame('paid', $this->transaction->fresh()->status_pembayaran);
        $this->assertNotNull($payment->fresh()->tgl_pembayaran);
        $this->assertFalse($this->pos()->assertOk()->viewData('transactions')->contains('id_transaksi', $this->transaction->id_transaksi));
        $this->postJson(route('kasir.transaksi.pay-cash', $this->transaction->id_transaksi), ['cash_amount' => 2000])->assertConflict();
        $again = app(PaymentService::class)->payQris($this->transaction->id_transaksi);
        $this->assertSame($payment->id_pembayaran, $again->id_pembayaran);
        $this->assertSame($before, $this->snapshot());
    }

    public static function recoveryPaths(): array
    {
        return [['webhook'], ['manual status recovery']];
    }

    public static function affectedTransactions(): array
    {
        // Verified local evidence: both are finalized, unpaid QRIS with no success date/journal.
        return [['TRX-000033', 200000, [[1, 200000, 'jasa', '412']]],
            ['TRX-000034', 294789, [[1, 11339, 'obat', '411'], [10, 28345, 'obat', '411']]]];
    }

    #[DataProvider('affectedTransactions')]
    public function test_verified_affected_record_shapes_are_pending_recovery_not_successful_payment(string $id, int $total, array $items): void
    {
        $transaction = TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id,
            'id_kasir' => $this->transaction->id_kasir, 'tgl_transaksi' => '2026-11-09',
            'subtotal' => $total, 'total' => $total, 'status_pembayaran' => 'unpaid']);
        $transaction->forceFill(['finalized_at' => '2026-11-09 16:08:01'])->save();
        foreach ($items as $index => [$quantity, $price, $type, $account]) {
            $itemId = $type === 'jasa' ? 'JSA001' : 'MED-'.$id.'-'.$index;
            Item::create(['id_item' => $itemId, 'nama_item' => $itemId, 'tipe_item' => $type, 'harga_default' => $price,
                'satuan' => $type === 'jasa' ? 'jasa' : 'tablet', 'stok' => 100, 'kode_akun_pendapatan' => $account, 'is_active' => true]);
            DetailTransaksi::create(['id_transaksi' => $id, 'id_item' => $itemId, 'nama_item_snapshot' => $itemId,
                'qty' => $quantity, 'harga_satuan' => $price, 'subtotal' => $quantity * $price,
                'satuan_snapshot' => $type === 'jasa' ? 'jasa' : 'tablet', 'source' => 'manual', 'kode_akun_pendapatan' => $account]);
        }
        Pembayaran::create(['id_pembayaran' => 'PAY-'.$id, 'id_transaksi' => $id, 'metode_pembayaran' => 'qris',
            'status_pembayaran' => 'unpaid', 'gross_amount' => $total, 'net_amount' => 0,
            'order_id' => 'ORDER-'.$id, 'snap_token' => 'TOKEN-'.$id, 'tgl_pembayaran' => null]);
        $before = $this->snapshot();
        $response = $this->get(route('kasir.pos.index', ['trx' => $id]))->assertOk();
        $this->assertTrue($response->viewData('isLocked'));
        $this->assertFalse($response->viewData('hasSuccessfulPayment'));
        $this->assertFalse($response->viewData('paymentDisabled'));
        $this->assertTrue($response->viewData('qrisFlags')['is_in_progress']);
        $this->assertSame($total, $response->viewData('summary')['total']);
        $this->assertTrue($response->viewData('transactions')->contains('id_transaksi', $id));
        $response->assertSee('Lanjutkan / Cek QRIS')->assertDontSee('sudah lunas.');
        $this->assertSame(0, DB::table('jurnal_entries')->count());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_browser_state_locks_immediately_after_qris_creation_and_success_requires_verified_recovery(): void
    {
        $html = $this->pos()->assertOk()->getContent();
        $patterns = [
            '/const lockForQris = .*?(?=\s+let nextItemPage)/s',
            '/const requestQris = .*?(?=\s+qrisPayButton\?\.addEventListener)/s',
            '/const openSnap = .*?(?=\s+const requestQris)/s',
            '/const syncQrisStatus = .*?(?=\s+openProduct\?\.addEventListener)/s',
        ];
        $functions = [];
        foreach ($patterns as $pattern) {
            preg_match($pattern, $html, $match);
            $this->assertNotEmpty($match);
            $functions[] = $match[0];
        }
        $script = 'const actions = '.json_encode(implode("\n", $functions)).";\n".<<<'JS'
const assert = require('node:assert/strict');
let qrisPayment=null, isLocked=false, cartEditingDisabled=false, cashWaitingForQris=false, qrisSubmitting=false;
let creations=0, recoveries=0, reloads=0, callbacks;
const selectedId='TRX-STATE', paymentDisabled=false, csrfToken='csrf';
const controls=Array.from({length:6},()=>({disabled:false}));
const cashAmount={disabled:false}, cashPayButton={disabled:false};
const qrisStatusButton={disabled:true}, qrisPayButton={disabled:false,dataset:{}};
const label={textContent:'Bayar'}, openPayment={querySelector:()=>label};
const document={querySelectorAll:()=>controls};
const showQrisMessage=()=>{};
const window={snap:{pay:(token,handlers)=>{assert.equal(token,'TOKEN');callbacks=handlers;}},location:{href:'',reload:()=>reloads++}};
const fetch=async url=>{
    if(url.includes('pay-qris')){
        creations++;
        await new Promise(setImmediate);
        return {ok:true,json:async()=>({success:true,transaksi_status:'unpaid',pembayaran:{snap_token:'TOKEN',order_id:'ORDER'}})};
    }
    recoveries++;
    return {ok:true,json:async()=>({success:true,transaksi_status:'unpaid'})};
};
eval(actions+'\n globalThis.create = requestQris;');
(async()=>{
    globalThis.create();globalThis.create();
    await new Promise(setImmediate);await new Promise(setImmediate);
    assert.equal(creations,1);
    assert.equal(isLocked,true);assert.equal(cartEditingDisabled,true);assert.equal(cashWaitingForQris,true);
    assert.ok(controls.every(control=>control.disabled));
    assert.equal(cashAmount.disabled,true);assert.equal(cashPayButton.disabled,true);
    assert.equal(qrisStatusButton.disabled,false);assert.equal(qrisPayButton.dataset.qrisAction,'continue');
    assert.equal(label.textContent,'Lanjutkan / Cek QRIS');
    callbacks.onSuccess();await new Promise(setImmediate);await new Promise(setImmediate);
    assert.equal(recoveries,1);assert.equal(window.location.href,'');assert.equal(reloads,1);
    callbacks.onClose();assert.equal(reloads,2);assert.equal(creations,1);
})().catch(error=>{console.error(error);process.exitCode=1;});
JS;
        $node = (new \Symfony\Component\Process\ExecutableFinder)->find('node');
        $this->assertNotNull($node);
        $process = new \Symfony\Component\Process\Process([$node, '-e', $script]);
        $process->mustRun();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }

    private function attempt(string $method, string $status, string $id, string $created = '2026-11-09 10:00:00', bool $successful = false): Pembayaran
    {
        $legacy = ! in_array($status, ['unpaid', 'paid_by_customer', 'settled_to_bank', 'expired', 'failed'], true);
        if ($legacy) {
            DB::statement('PRAGMA ignore_check_constraints=ON');
        }
        try {
            $payment = Pembayaran::create(['id_pembayaran' => $id, 'id_transaksi' => $this->transaction->id_transaksi,
                'metode_pembayaran' => $method, 'status_pembayaran' => $status, 'gross_amount' => 2000,
                'order_id' => 'ORDER-'.$id, 'snap_token' => 'TOKEN-'.$id,
                'tgl_pembayaran' => $successful ? $created : null, 'created_at' => $created]);
            $payment->forceFill(['created_at' => $created, 'updated_at' => $created])->save();

            return $payment;
        } finally {
            if ($legacy) {
                DB::statement('PRAGMA ignore_check_constraints=OFF');
            }
        }
    }

    private function pos(): \Illuminate\Testing\TestResponse
    {
        return $this->get(route('kasir.pos.index', ['trx' => $this->transaction->id_transaksi]));
    }

    private function assertDisabled(string $html, string $query, bool $expected = true): void
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $nodes = (new \DOMXPath($document))->query($query);
        $this->assertGreaterThan(0, $nodes->length, $query);
        foreach ($nodes as $node) {
            $this->assertSame($expected, $node->hasAttribute('disabled'), $query);
        }
    }

    private function snapshot(): array
    {
        $tables = ['transaksi_penjualans', 'detail_transaksis', 'pembayarans', 'jurnal_entries', 'items'];

        return array_map(fn ($table) => DB::table($table)->get()->toJson(), $tables);
    }
}
