<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\JurnalEntry;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\Satuan;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\IndonesianNumberToWords;
use App\Services\Kasir\PosCartService;
use App\Services\MidtransHttpClient;
use App\Services\MidtransWebhookService;
use App\Services\PaymentJournalService;
use App\Services\PaymentService;
use App\Services\SettlementService;
use App\Services\TransaksiPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SalesTransactionPostingLockTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    private int $sequence = 0;

    #[DataProvider('r1MdrCases')]
    public function test_r1_settings_to_payment_journal_and_recovery(int $subtotal, int $discount, int $amount, string $rate, int $threshold, int $mdr, bool $recovery): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin)->post(route('admin.settings.update'), [
            'section' => 'qris', 'qris_mdr_percent' => $rate, 'qris_mdr_free_threshold' => $threshold,
        ])->assertSessionHasNoErrors();
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => $subtotal, 'subtotal' => $subtotal]);
        $fixture['trx']->update(['subtotal' => $subtotal, 'diskon' => $discount, 'total' => $amount]);
        $payment = $this->qrisPayment($fixture['trx'], $amount);
        $payload = ['order_id' => $payment->order_id, 'transaction_status' => 'settlement', 'gross_amount' => (string) $amount];
        if ($recovery) {
            Http::fake(['https://api.sandbox.midtrans.com/v2/*/status' => Http::response($payload)]);
            app(PaymentService::class)->syncQrisStatus($fixture['trx']->id_transaksi);
        } else {
            app(MidtransWebhookService::class)->handle($payload);
        }
        $payment->refresh();
        $this->assertSame($amount, (int) $payment->gross_amount);
        $this->assertSame($mdr, (int) $payment->mdr_amount);
        $this->assertSame($mdr, (int) $payment->fee_mdr);
        $this->assertSame($amount - $mdr, (int) $payment->net_amount);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->orderBy('id')->get();
        $this->assertSame($amount - $mdr, (int) $entries->where('kode_akun', '113')->sum('nominal'));
        $this->assertSame($mdr, (int) $entries->where('kode_akun', '521')->sum('nominal'));
        $this->assertSame($mdr > 0 ? 1 : 0, $entries->where('kode_akun', '521')->count());
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $saved = $payment->getRawOriginal();
        $this->post(route('admin.settings.update'), [
            'section' => 'qris', 'qris_mdr_percent' => '2', 'qris_mdr_free_threshold' => 0,
        ])->assertSessionHasNoErrors();
        app(MidtransWebhookService::class)->handle($payload);
        app(PaymentService::class)->syncQrisStatus($fixture['trx']->id_transaksi);
        $this->assertSame($saved, $payment->fresh()->getRawOriginal());
        $this->assertSame($entries->toArray(), JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->orderBy('id')->get()->toArray());
    }

    public static function r1MdrCases(): array
    {
        $cases = [];
        foreach ([false, true] as $recovery) {
            foreach ([[99999, 0, 99999, '0.7', 100000, 0], [100000, 0, 100000, '0.7', 100000, 0],
                [100001, 0, 100001, '0.7', 100000, 700], [199141, 0, 199141, '0.7', 100000, 1394],
                [150000, 10, 135000, '0.7', 100000, 945], [125000, 20, 100000, '0.7', 100000, 0],
                [199141, 0, 199141, '1', 100000, 1991], [199141, 0, 199141, '0.7', 200000, 0],
                [75000, 0, 75000, '0.7', 0, 525], [150000, 0, 150000, '0', 100000, 0]] as $case) {
                $cases[] = [...$case, $recovery];
            }
        }

        return $cases;
    }

    public function test_r1_missing_journal_recovery_uses_saved_historical_mdr(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 2000);
        $payment->forceFill(['status_pembayaran' => 'paid_by_customer', 'fee_mdr' => 14, 'mdr_amount' => 14, 'net_amount' => 1986])->save();
        $fixture['trx']->update(['status_pembayaran' => 'paid']);
        $before = $payment->refresh()->getRawOriginal();
        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '2000']);
        $this->assertSame($before, $payment->fresh()->getRawOriginal());
        $this->assertSame(14, (int) JurnalEntry::where('ref_id', $payment->id_pembayaran)->where('kode_akun', '521')->sum('nominal'));
    }

    public function test_unposted_unpaid_transaction_remains_editable(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.qty', [$fixture['trx']->id_transaksi, $fixture['detail']->id_detail]), ['qty' => 3])
            ->assertRedirect();

        $this->assertSame(3, $fixture['detail']->refresh()->qty);
        $this->assertFalse(app(PosCartService::class)->isLocked($fixture['trx']->refresh()));
    }

    #[DataProvider('nonRevenueJournalTypes')]
    public function test_non_matching_journal_does_not_trigger_revenue_lock(string $type, bool $sameTransaction): void
    {
        $fixture = $this->fixture();
        $this->journal($type, $sameTransaction ? $fixture['trx']->id_transaksi : 'TRX-OTHER');

        $this->assertFalse(app(PosCartService::class)->hasRevenuePosting($fixture['trx']));
        $this->assertFalse(app(PosCartService::class)->isLocked($fixture['trx']));
    }

    public static function nonRevenueJournalTypes(): array
    {
        return [
            'payment' => ['payment', true],
            'settlement' => ['settlement', true],
            'doctor fee' => ['doctor_fee', true],
            'doctor fee settlement' => ['doctor_fee_settlement', true],
            'unrelated revenue' => ['revenue', false],
        ];
    }

    #[DataProvider('postedPaymentStates')]
    public function test_revenue_posting_remains_authoritative_across_payment_lifecycle(string $trxStatus, ?string $paymentStatus): void
    {
        $fixture = $this->fixture();
        $fixture['trx']->status_pembayaran = $trxStatus;
        $fixture['trx']->save();
        if ($paymentStatus !== null) {
            $this->payment($fixture['trx'], $paymentStatus);
        }
        $this->journal('revenue', $fixture['trx']->id_transaksi);

        $this->assertTrue(app(PosCartService::class)->isLocked($fixture['trx']->refresh()));
    }

    public static function postedPaymentStates(): array
    {
        return [
            'unpaid' => ['unpaid', null],
            'pending QRIS representation' => ['unpaid', 'unpaid'],
            'expired QRIS' => ['unpaid', 'expired'],
            'cancel deny or failure representation' => ['unpaid', 'failed'],
            'paid by customer' => ['paid', 'paid_by_customer'],
            'settled to bank' => ['paid', 'settled_to_bank'],
            'transaction pending' => ['pending', null],
        ];
    }

    public function test_finalize_is_idempotent_without_journal_and_reduces_stock_once(): void
    {
        $fixture = $this->fixture();
        $service = app(TransaksiPostingService::class);

        $first = $service->finalize($fixture['trx']);
        $snapshot = $first->only(['subtotal', 'diskon', 'total', 'status_pembayaran']);
        $detailSnapshot = $fixture['detail']->refresh()->toArray();
        $journalSnapshot = JurnalEntry::where('ref_id', $first->id_transaksi)->orderBy('id')->get()->toArray();

        $this->assertSame('unpaid', $first->status_pembayaran);
        $this->assertNotNull($first->finalized_at);
        $this->assertSame(98, $fixture['item']->refresh()->stok);
        $this->assertSame([], $journalSnapshot);
        $this->assertTrue(app(PosCartService::class)->isLocked($first));

        $second = $service->finalize($fixture['trx']);

        $this->assertSame($snapshot, $second->only(array_keys($snapshot)));
        $this->assertSame($first->finalized_at->toISOString(), $second->finalized_at->toISOString());
        $this->assertSame(98, $fixture['item']->refresh()->stok);
        $this->assertSame($detailSnapshot, $fixture['detail']->refresh()->toArray());
        $this->assertSame($journalSnapshot, JurnalEntry::where('ref_id', $first->id_transaksi)->orderBy('id')->get()->toArray());
    }

    public function test_medicine_only_transaction_can_finalize_without_patient_doctor_or_rme(): void
    {
        $fixture = $this->fixture();
        $fixture['trx']->update(['id_pasien' => null, 'id_dokter' => null, 'id_rme' => null]);

        $result = app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $this->assertSame('unpaid', $result->status_pembayaran);
        $this->assertNotNull($result->finalized_at);
        $this->assertSame(98, $fixture['item']->refresh()->stok);
        $this->assertTrue(app(PosCartService::class)->isLocked($result));
        $this->assertDatabaseMissing('jurnal_entries', ['ref_id' => $result->id_transaksi]);
        $this->assertNull($result->id_pasien);
        $this->assertNull($result->id_dokter);
        $this->assertNull($result->id_rme);
    }

    public function test_finalization_does_not_require_revenue_coas(): void
    {
        $fixture = $this->fixture(accounts: false);
        $before = $fixture['trx']->only(['subtotal', 'diskon', 'total', 'status_pembayaran']);

        $result = app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $this->assertSame('unpaid', $result->status_pembayaran);
        $this->assertNotNull($result->finalized_at);
        $this->assertSame(98, $fixture['item']->refresh()->stok);
        $this->assertSame($before, $fixture['trx']->refresh()->only(array_keys($before)));
        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'revenue', 'ref_id' => $fixture['trx']->id_transaksi]);
    }

    #[DataProvider('cartMutations')]
    public function test_crafted_cart_mutations_cannot_change_posted_transaction(string $operation): void
    {
        $fixture = $this->fixture();
        $this->journal('revenue', $fixture['trx']->id_transaksi);
        $before = $this->snapshot($fixture);

        $response = match ($operation) {
            'identity' => $this->actingAs($fixture['cashier']->user)->post(
                route('kasir.pos.transaksi.identity', $fixture['trx']->id_transaksi),
                ['id_pasien' => $this->patient()->id_pasien, 'id_dokter' => $this->doctor()->id_dokter]
            ),
            'discount' => $this->actingAs($fixture['cashier']->user)->post(
                route('kasir.pos.transaksi.discount', $fixture['trx']->id_transaksi),
                ['discount_percent' => 40]
            ),
            'add' => $this->actingAs($fixture['cashier']->user)->post(
                route('kasir.pos.items.add', $fixture['trx']->id_transaksi),
                ['id_item' => $this->item()->id_item]
            ),
            'quantity' => $this->actingAs($fixture['cashier']->user)->post(
                route('kasir.pos.items.qty', [$fixture['trx']->id_transaksi, $fixture['detail']->id_detail]),
                ['qty' => 9]
            ),
            'unit' => $this->actingAs($fixture['cashier']->user)->post(
                route('kasir.pos.items.unit', [$fixture['trx']->id_transaksi, $fixture['detail']->id_detail]),
                ['satuan' => 'strip']
            ),
            'remove' => $this->actingAs($fixture['cashier']->user)->post(
                route('kasir.pos.items.remove', [$fixture['trx']->id_transaksi, $fixture['detail']->id_detail])
            ),
            'delete' => $this->actingAs($fixture['cashier']->user)->delete(
                route('kasir.pos.transaksi.destroy', $fixture['trx']->id_transaksi)
            ),
        };

        if ($operation === 'discount') {
            $response->assertSessionHasErrors('transaksi');
        } else {
            $response->assertStatus(409);
        }
        $this->assertSame($before, $this->snapshot($fixture));
    }

    public static function cartMutations(): array
    {
        return [
            'identity' => ['identity'],
            'discount' => ['discount'],
            'add item' => ['add'],
            'quantity' => ['quantity'],
            'unit' => ['unit'],
            'remove item' => ['remove'],
            'delete transaction' => ['delete'],
        ];
    }

    public function test_existing_posted_rme_transaction_is_selected_read_only_without_sync_or_duplicate(): void
    {
        $fixture = $this->fixture(withRme: true);
        $this->journal('revenue', $fixture['trx']->id_transaksi);
        $otherDraft = $this->fixture();
        $before = $this->snapshot($fixture);
        $otherBefore = $this->snapshot($otherDraft);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), [
                'id_rme' => $fixture['rme']->id_rme,
                'selected_transaksi_id' => $otherDraft['trx']->id_transaksi,
            ])
            ->assertSessionHasErrors('transaksi');

        $this->assertNull($fixture['cashier']->refresh()->active_transaksi_id);
        $this->assertSame($before, $this->snapshot($fixture));
        $this->assertSame($otherBefore, $this->snapshot($otherDraft));
        $this->assertSame(1, TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->count());
    }

    public function test_rme_can_be_selected_directly_without_an_active_transaction_and_reuses_editable_transaction(): void
    {
        $fixture = $this->fixture(withRme: true);
        $this->serviceItem('JSA001', 10000);
        $this->assertNull($fixture['cashier']->active_transaksi_id);

        $index = $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.pos.index'));

        $index->assertOk();
        $index->assertViewHas('rmeVisits', fn ($rows) => ! $rows->contains('id_rme', $fixture['rme']->id_rme));

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]));

        $this->assertSame($fixture['trx']->id_transaksi, $fixture['cashier']->refresh()->active_transaksi_id);
        $this->assertSame(1, TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->count());
        $this->assertFalse(app(PosCartService::class)->isLocked($fixture['trx']->refresh()));
    }

    public function test_history_does_not_offer_posted_transaction_for_deletion(): void
    {
        $fixture = $this->fixture();
        $this->journal('revenue', $fixture['trx']->id_transaksi);

        $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.riwayat.index'))
            ->assertOk()
            ->assertDontSee('value="'.$fixture['trx']->id_transaksi.'"', false);
    }

    public function test_pos_displays_posted_unpaid_transaction_as_read_only(): void
    {
        $fixture = $this->fixture();
        $this->journal('revenue', $fixture['trx']->id_transaksi);

        $response = $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]));

        $response->assertOk();
        $this->assertTrue($response->viewData('isLocked'));
        $this->assertSame('Transaksi sudah diposting. Keranjang tidak dapat diedit.', $response->viewData('lockMessage'));
        $response->assertSee('data-read-only-notice', false);
        $response->assertSee('Transaksi sudah diposting. Keranjang tidak dapat diedit.');
        $this->assertControlDisabled($response->getContent(), 'data-cart-control="add-item"');
        $this->assertControlDisabled($response->getContent(), 'data-cart-control="quantity"');
        $this->assertControlDisabled($response->getContent(), 'data-cart-control="remove-item"');
        $this->assertControlDisabled($response->getContent(), 'data-cart-control="discount-input"');
        $this->assertControlDisabled($response->getContent(), 'data-cart-control="discount-apply"');
        $this->assertControlDisabled($response->getContent(), 'data-transaction-control="delete"');
        $response->assertDontSee(route('kasir.pos.transaksi.identity', $fixture['trx']->id_transaksi), false);
        $this->assertControlEnabled($response->getContent(), 'data-payment-control="cash-amount"');
        $this->assertControlEnabled($response->getContent(), 'data-payment-control="cash-submit"');
        $this->assertControlEnabled($response->getContent(), 'data-open-payment');
        $this->assertControlEnabled($response->getContent(), 'data-qris-action="create"');
    }

    public function test_posted_unpaid_unit_control_is_read_only_when_multiple_units_exist(): void
    {
        $fixture = $this->fixture();
        $tablet = Satuan::create(['kode' => 'tablet', 'nama' => 'Tablet']);
        $strip = Satuan::create(['kode' => 'strip', 'nama' => 'Strip']);
        ItemUnit::create([
            'id_item' => $fixture['item']->id_item,
            'satuan_id' => $tablet->id,
            'factor_to_base' => 1,
            'is_default' => true,
        ]);
        ItemUnit::create([
            'id_item' => $fixture['item']->id_item,
            'satuan_id' => $strip->id,
            'factor_to_base' => 10,
            'is_default' => false,
        ]);
        $this->journal('revenue', $fixture['trx']->id_transaksi);

        $response = $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]));

        $response->assertOk();
        $this->assertStringNotContainsString('name="satuan"', $response->getContent());
        $this->assertStringContainsString('TABLET', $response->getContent());
    }

    public function test_unposted_draft_keeps_cart_and_payment_controls_available(): void
    {
        $fixture = $this->fixture();

        $response = $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]));

        $response->assertOk();
        $response->assertDontSee('data-read-only-notice', false);
        $this->assertControlEnabled($response->getContent(), 'data-cart-control="add-item"');
        $this->assertControlEnabled($response->getContent(), 'data-cart-control="quantity"');
        $this->assertControlEnabled($response->getContent(), 'data-cart-control="remove-item"');
        $this->assertControlEnabled($response->getContent(), 'data-cart-control="discount-input"');
        $this->assertControlEnabled($response->getContent(), 'data-cart-control="discount-apply"');
        $this->assertControlEnabled($response->getContent(), 'data-transaction-control="delete"');
        $this->assertControlEnabled($response->getContent(), 'data-payment-control="cash-submit"');
        $this->assertControlEnabled($response->getContent(), 'data-qris-action="create"');
    }

    public function test_posted_transaction_with_active_qris_keeps_recovery_controls_but_disables_cash(): void
    {
        $fixture = $this->fixture();
        $this->journal('revenue', $fixture['trx']->id_transaksi);
        $this->payment($fixture['trx'], 'unpaid');

        $response = $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]));

        $response->assertOk();
        $this->assertControlDisabled($response->getContent(), 'data-payment-control="cash-amount"');
        $this->assertControlDisabled($response->getContent(), 'data-payment-control="cash-submit"');
        $response->assertDontSee('Reset Pembayaran')->assertSee('Cek Status QRIS');
        $response->assertDontSee('data-qris-action="continue"', false);
        $this->assertControlDisabled($response->getContent(), 'data-cart-control="add-item"');
    }

    public function test_history_bulk_delete_rejects_posted_transaction_and_preserves_everything(): void
    {
        $fixture = $this->fixture();
        $this->journal('revenue', $fixture['trx']->id_transaksi);
        $payment = $this->payment($fixture['trx'], 'expired');
        $before = $this->snapshot($fixture);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.riwayat.bulk-delete'), ['ids' => [$fixture['trx']->id_transaksi]])
            ->assertStatus(422);

        $this->assertSame($before, $this->snapshot($fixture));
        $this->assertDatabaseHas('pembayarans', ['id_pembayaran' => $payment->id_pembayaran]);
    }

    public function test_mixed_history_bulk_delete_fails_atomically(): void
    {
        $posted = $this->fixture();
        $draft = $this->fixture();
        $this->journal('revenue', $posted['trx']->id_transaksi);

        $this->actingAs($posted['cashier']->user)
            ->post(route('kasir.riwayat.bulk-delete'), [
                'ids' => [$draft['trx']->id_transaksi, $posted['trx']->id_transaksi, $draft['trx']->id_transaksi],
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('transaksi_penjualans', ['id_transaksi' => $posted['trx']->id_transaksi]);
        $this->assertDatabaseHas('transaksi_penjualans', ['id_transaksi' => $draft['trx']->id_transaksi]);
        $this->assertDatabaseHas('detail_transaksis', ['id_detail' => $posted['detail']->id_detail]);
        $this->assertDatabaseHas('detail_transaksis', ['id_detail' => $draft['detail']->id_detail]);
    }

    public function test_history_bulk_delete_deduplicates_ids_before_validation(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.riwayat.bulk-delete'), [
                'ids' => [$fixture['trx']->id_transaksi, $fixture['trx']->id_transaksi],
            ])
            ->assertOk();

        $this->assertDatabaseMissing('transaksi_penjualans', ['id_transaksi' => $fixture['trx']->id_transaksi]);
        $this->assertDatabaseMissing('detail_transaksis', ['id_detail' => $fixture['detail']->id_detail]);
    }

    public function test_resetting_pending_qris_is_rejected_without_reopening_posted_cart(): void
    {
        $fixture = $this->fixture();
        $this->journal('revenue', $fixture['trx']->id_transaksi);
        $payment = $this->payment($fixture['trx'], 'unpaid');
        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.reset-payment', $fixture['trx']->id_transaksi))->assertStatus(409);
        $this->assertSame('unpaid', $payment->refresh()->status_pembayaran);
        $this->assertTrue(app(PosCartService::class)->isLocked($fixture['trx']->refresh()));
    }

    public function test_pending_qris_reset_is_rejected_and_existing_session_is_reused(): void
    {
        $fixture = $this->fixture();
        $old = $this->qrisPayment($fixture['trx'], 2000);
        $old->snap_token = 'old-snap-token';
        $old->save();
        $before = $old->fresh()->toArray();
        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.reset-payment', $fixture['trx']->id_transaksi))->assertStatus(409);
        $this->assertSame($before, $old->fresh()->toArray());
        $fake = Mockery::mock(MidtransHttpClient::class);
        $fake->shouldNotReceive('createSnapTransaction');
        $this->app->instance(MidtransHttpClient::class, $fake);
        $same = app(PaymentService::class)->payQris($fixture['trx']->id_transaksi);
        $this->assertSame($old->id_pembayaran, $same->id_pembayaran);
        $this->assertSame($old->order_id, $same->order_id);
        $this->assertDatabaseCount('pembayarans', 1);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_successful_qris_cannot_be_reset(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 2000);
        $payment->status_pembayaran = 'paid_by_customer';
        $payment->save();
        $fixture['trx']->status_pembayaran = 'paid';
        $fixture['trx']->save();

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.reset-payment', $fixture['trx']->id_transaksi))
            ->assertStatus(409);

        $this->assertSame('paid_by_customer', $payment->refresh()->status_pembayaran);
        $this->assertDatabaseMissing('pembayarans', ['status_pembayaran' => 'expired']);
    }

    public function test_settled_qris_cannot_be_reset(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 2000);
        $payment->status_pembayaran = 'settled_to_bank';
        $payment->save();
        $fixture['trx']->status_pembayaran = 'paid';
        $fixture['trx']->save();

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.reset-payment', $fixture['trx']->id_transaksi))
            ->assertStatus(409);

        $this->assertSame('settled_to_bank', $payment->refresh()->status_pembayaran);
    }

    public function test_cash_payment_cannot_use_qris_reset_flow(): void
    {
        $fixture = $this->fixture();
        $payment = Pembayaran::create([
            'id_pembayaran' => 'CASH-'.$this->nextId(),
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'metode_pembayaran' => 'cash',
            'status_pembayaran' => 'unpaid',
            'gross_amount' => 2000,
        ]);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.reset-payment', $fixture['trx']->id_transaksi))
            ->assertStatus(409);

        $this->assertSame('unpaid', $payment->refresh()->status_pembayaran);
    }

    public function test_cash_payment_auto_finalizes_without_inheriting_a_finalization_journal(): void
    {
        $fixture = $this->fixture();
        $first = app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));

        $this->assertDatabaseMissing('jurnal_entries', ['ref_id' => $fixture['trx']->id_transaksi]);
        $this->assertSame('paid', $fixture['trx']->refresh()->status_pembayaran);
        $this->assertSame($first->finalized_at->toISOString(), $fixture['trx']->refresh()->finalized_at->toISOString());
        $this->assertSame('paid_by_customer', $payment->status_pembayaran);
        $this->assertSame(98, $fixture['item']->refresh()->stok);
    }

    public function test_cash_payment_posts_balanced_medicine_journal_only_after_confirmation(): void
    {
        $fixture = $this->fixture();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'payment']);

        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(2000, (int) $entries->where('kode_akun', '111')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(2000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame('Kas', $entries->firstWhere('kode_akun', '111')->keterangan);
        $this->assertSame('Penjualan Obat', $entries->firstWhere('kode_akun', '411')->keterangan);
        $this->assertSame(0, $entries->where('kode_akun', '212')->count());
        $this->assertSame(0, $entries->where('kode_akun', '213')->count());
        $this->assertSame(
            (int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'),
            (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal')
        );
    }

    public function test_cash_payment_uses_configured_cash_account(): void
    {
        $fixture = $this->fixture();
        Setting::set('coa_kas_code', '112');

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(2000, (int) $entries->where('kode_akun', '112')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '111')->where('posisi_dr_cr', 'D')->count());
        $this->assertSame(2000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
    }

    public function test_cash_consultation_payment_splits_only_the_consultation_item(): void
    {
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $fixture['detail']->update([
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'qty' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '412',
        ]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(100000, (int) $entries->where('kode_akun', '111')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(40000, (int) $entries->where('kode_akun', '412')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(60000, (int) $entries->where('kode_akun', '212')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame('Pendapatan Jasa Konsultasi', $entries->firstWhere('kode_akun', '412')->keterangan);
        $this->assertSame('Utang Jasa Dokter', $entries->firstWhere('kode_akun', '212')->keterangan);
        $this->assertSame(0, $entries->where('kode_akun', '511')->count());
    }

    public function test_cash_consultation_payment_uses_configured_global_honor_percent(): void
    {
        Setting::set('doctor_fee_percent', '55');
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $fixture['detail']->update([
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'qty' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '412',
        ]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(55000, (int) $entries->where('kode_akun', '212')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(45000, (int) $entries->where('kode_akun', '412')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame((int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'), (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
    }

    public function test_setting_change_does_not_rewrite_existing_honor_journal(): void
    {
        Setting::set('doctor_fee_percent', '60');
        $first = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $first['detail']->update(['id_item' => $service->id_item, 'nama_item_snapshot' => $service->nama_item, 'qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000, 'kode_akun_pendapatan' => '412']);
        $first['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        app(TransaksiPostingService::class)->finalize($first['trx']);
        $firstPayment = app(PaymentService::class)->payCash($first['trx']->id_transaksi, $this->cashTenderFor($first['trx']->id_transaksi));

        Setting::set('doctor_fee_percent', '55');
        $second = $this->fixture();
        $second['detail']->update(['id_item' => 'JSA001', 'nama_item_snapshot' => 'KONSULTASI DOKTER', 'qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000, 'kode_akun_pendapatan' => '412']);
        $second['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        app(TransaksiPostingService::class)->finalize($second['trx']);
        $secondPayment = app(PaymentService::class)->payCash($second['trx']->id_transaksi, $this->cashTenderFor($second['trx']->id_transaksi));

        $this->assertSame(60000, (int) JurnalEntry::where('ref_type', 'payment')->where('ref_id', $firstPayment->id_pembayaran)->where('kode_akun', '212')->sum('nominal'));
        $this->assertSame(55000, (int) JurnalEntry::where('ref_type', 'payment')->where('ref_id', $secondPayment->id_pembayaran)->where('kode_akun', '212')->sum('nominal'));
    }

    public function test_cash_unrelated_service_item_is_not_split_as_doctor_honor(): void
    {
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA002', 35000, '413');
        $fixture['detail']->update([
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'qty' => 1,
            'harga_satuan' => 35000,
            'subtotal' => 35000,
            'kode_akun_pendapatan' => '413',
        ]);
        $fixture['trx']->update(['subtotal' => 35000, 'total' => 35000]);

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(35000, (int) $entries->where('kode_akun', '413')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '212')->count());
        $this->assertSame(0, $entries->where('kode_akun', '511')->count());
    }

    public function test_cash_mixed_payment_keeps_medicine_separate_from_consultation_split(): void
    {
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 50000, 'subtotal' => 50000]);
        DetailTransaksi::create([
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'satuan_snapshot' => 'layanan',
            'qty' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '412',
            'source' => 'manual',
        ]);
        $fixture['trx']->update(['subtotal' => 150000, 'total' => 150000]);

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(50000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(40000, (int) $entries->where('kode_akun', '412')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(60000, (int) $entries->where('kode_akun', '212')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(150000, (int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'));
    }

    public function test_cash_mixed_global_discount_allocates_before_consultation_split(): void
    {
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 50000, 'subtotal' => 50000]);
        DetailTransaksi::create([
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'satuan_snapshot' => 'layanan',
            'qty' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '412',
            'source' => 'manual',
        ]);
        $fixture['trx']->update(['subtotal' => 150000, 'diskon' => 10, 'total' => 135000]);

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(135000, (int) $payment->gross_amount);
        $this->assertSame(135000, (int) $entries->where('kode_akun', '111')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(50000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(36000, (int) $entries->where('kode_akun', '412')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(54000, (int) $entries->where('kode_akun', '212')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(5000, (int) $entries->where('kode_akun', '414')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertTrue($entries->contains(fn ($entry) => str_contains((string) $entry->keterangan, 'obat 5000')));
        $this->assertTrue($entries->contains(fn ($entry) => str_contains((string) $entry->keterangan, 'konsultasi 10000')));
        $this->assertSame(
            (int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'),
            (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal')
        );
    }

    public function test_cash_discount_remains_visible_as_contra_revenue(): void
    {
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000]);
        $fixture['trx']->update(['subtotal' => 100000, 'diskon' => 10, 'total' => 90000]);

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(90000, (int) $entries->where('kode_akun', '111')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(10000, (int) $entries->where('kode_akun', '414')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(100000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertStringStartsWith('Potongan Penjualan', (string) $entries->firstWhere('kode_akun', '414')->keterangan);
    }

    public function test_repeated_cash_payment_returns_existing_payment_without_duplicate_journal(): void
    {
        $fixture = $this->fixture();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $first = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $firstCount = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $first->id_pembayaran)->count();
        $second = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));

        $this->assertSame($first->id_pembayaran, $second->id_pembayaran);
        $this->assertSame($firstCount, JurnalEntry::where('ref_type', 'payment')->where('ref_id', $first->id_pembayaran)->count());
        $this->assertSame(1, Pembayaran::where('id_transaksi', $fixture['trx']->id_transaksi)->where('metode_pembayaran', 'cash')->count());
    }

    public function test_cash_journal_uses_successful_payment_timestamp(): void
    {
        $fixture = $this->fixture();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $paymentTime = now()->setDate(2027, 2, 3)->setTime(14, 25, 30);
        $this->travelTo($paymentTime);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $entry = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->firstOrFail();

        $this->assertSame('2027-02-03', $entry->tgl_jurnal->toDateString());
        $this->assertSame($paymentTime->toDateTimeString(), $entry->created_at->toDateTimeString());
        $this->travelBack();
    }

    public function test_qris_creation_with_fake_client_does_not_inherit_a_finalization_journal(): void
    {
        $fixture = $this->fixture();
        $fake = Mockery::mock(MidtransHttpClient::class);
        $fake->shouldReceive('createSnapTransaction')->once()->andReturn([
            'snap_token' => 'fake-token',
            'raw' => ['transaction_id' => 'fake-midtrans-id'],
        ]);
        $this->app->instance(MidtransHttpClient::class, $fake);

        $payment = app(PaymentService::class)->payQris($fixture['trx']->id_transaksi);

        $this->assertDatabaseMissing('jurnal_entries', ['ref_id' => $fixture['trx']->id_transaksi]);
        $this->assertSame('unpaid', $fixture['trx']->refresh()->status_pembayaran);
        $this->assertSame('fake-token', $payment->snap_token);
        $this->assertSame(2000, (int) $payment->gross_amount);
        $this->assertTrue(app(PosCartService::class)->isLocked($fixture['trx']));
    }

    public function test_qris_pending_remains_unpaid_without_a_journal(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 100000);

        app(MidtransWebhookService::class)->handle([
            'order_id' => $payment->order_id,
            'transaction_status' => 'pending',
            'gross_amount' => '100000.00',
            'payment_type' => 'qris',
        ]);

        $this->assertSame('unpaid', $payment->refresh()->status_pembayaran);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_qris_status_sync_processes_remote_settlement_through_existing_lifecycle(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 2000);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'order_id' => $payment->order_id,
                'transaction_status' => 'settlement',
                'fraud_status' => 'accept',
                'gross_amount' => '2000.00',
                'settlement_time' => '2027-02-03 14:25:30',
                'transaction_id' => 'MID-SYNC-SETTLEMENT',
            ], 200),
        ]);

        $result = app(PaymentService::class)->syncQrisStatus($fixture['trx']->id_transaksi);

        $this->assertSame('paid_by_customer', $result->status_pembayaran);
        $this->assertSame('paid', $fixture['trx']->refresh()->status_pembayaran);
        $this->assertSame('MID-SYNC-SETTLEMENT', $result->refresh()->midtrans_transaction_id);
        $this->assertGreaterThan(0, JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->count());
    }

    public function test_repeated_qris_status_sync_and_later_webhook_are_idempotent(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 2000);
        $payload = [
            'order_id' => $payment->order_id,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '2000.00',
            'settlement_time' => '2027-02-03 14:25:30',
            'transaction_id' => 'MID-SYNC-REPEAT',
        ];
        Http::fake(['https://api.sandbox.midtrans.com/v2/*/status' => Http::response($payload, 200)]);

        app(PaymentService::class)->syncQrisStatus($fixture['trx']->id_transaksi);
        $firstCount = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->count();
        app(PaymentService::class)->syncQrisStatus($fixture['trx']->id_transaksi);
        app(MidtransWebhookService::class)->handle($payload);

        $this->assertGreaterThan(0, $firstCount);
        $this->assertSame($firstCount, JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->count());
    }

    public function test_qris_status_sync_keeps_pending_unpaid_without_posting(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 2000);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'order_id' => $payment->order_id,
                'transaction_status' => 'pending',
                'gross_amount' => '2000.00',
            ], 200),
        ]);

        $result = app(PaymentService::class)->syncQrisStatus($fixture['trx']->id_transaksi);

        $this->assertSame('unpaid', $result->status_pembayaran);
        $this->assertSame('unpaid', $fixture['trx']->refresh()->status_pembayaran);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_qris_status_sync_rejects_order_and_amount_mismatches_without_mutation(): void
    {
        $fixture = $this->fixture();
        $payment = $this->qrisPayment($fixture['trx'], 2000);
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::sequence()
                ->push(['order_id' => 'OTHER-ORDER', 'transaction_status' => 'settlement', 'gross_amount' => '2000.00'], 200)
                ->push(['order_id' => $payment->order_id, 'transaction_status' => 'settlement', 'gross_amount' => '1999.00'], 200),
        ]);

        $this->expectException(RuntimeException::class);
        try {
            app(PaymentService::class)->syncQrisStatus($fixture['trx']->id_transaksi);
        } catch (RuntimeException $exception) {
            $this->assertSame('unpaid', $payment->refresh()->status_pembayaran);
            $this->assertSame('unpaid', $fixture['trx']->refresh()->status_pembayaran);
            $this->assertDatabaseCount('jurnal_entries', 0);
            throw $exception;
        }
    }

    public function test_cashier_qris_status_route_is_authorized_and_non_qris_is_rejected(): void
    {
        $fixture = $this->fixture();
        $this->qrisPayment($fixture['trx'], 2000);
        $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]))
            ->assertOk()
            ->assertSee('Cek Status QRIS');

        $this->actingAs($fixture['doctor']->user)
            ->postJson(route('kasir.pos.transaksi.sync-qris-status', $fixture['trx']))
            ->assertForbidden();

        $cashFixture = $this->fixture();
        Pembayaran::create([
            'id_pembayaran' => 'CASH-'.$this->nextId(),
            'id_transaksi' => $cashFixture['trx']->id_transaksi,
            'metode_pembayaran' => 'cash',
            'status_pembayaran' => 'unpaid',
            'gross_amount' => 2000,
        ]);
        $this->actingAs($cashFixture['cashier']->user)
            ->postJson(route('kasir.pos.transaksi.sync-qris-status', $cashFixture['trx']))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Status sinkronisasi hanya tersedia untuk pembayaran QRIS.');
    }

    public function test_qris_medicine_settlement_posts_net_clearing_mdr_and_gross_revenue(): void
    {
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = $this->qrisPayment($fixture['trx'], 100000);

        app(PaymentService::class)->handleMidtransSettlement($payment, [
            'gross_amount' => '100000.00',
            'settlement_time' => '2027-02-03 14:25:30',
            'transaction_id' => 'MID-QRIS-MEDICINE',
        ]);

        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(100000, (int) $entries->where('kode_akun', '113')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '521')->count());
        $this->assertSame('Dana QRIS dalam Settlement', $entries->firstWhere('kode_akun', '113')->keterangan);
        $this->assertNull($entries->firstWhere('kode_akun', '521'));
        $this->assertSame('Penjualan Obat', $entries->firstWhere('kode_akun', '411')->keterangan);
        $this->assertSame(100000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '112')->count());
        $this->assertSame(0, $entries->where('kode_akun', '213')->count());
        $this->assertSame((int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'), (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame('2027-02-03', $entries->first()->tgl_jurnal->toDateString());
        $this->assertSame('2027-02-03 14:25:30', $entries->first()->created_at->toDateTimeString());
        $this->assertSame('paid_by_customer', $payment->refresh()->status_pembayaran);
    }

    public function test_qris_consultation_settlement_uses_the_configured_global_honor_percent(): void
    {
        Setting::set('doctor_fee_percent', '55');
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $fixture['detail']->update([
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'satuan_snapshot' => 'layanan',
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '412',
        ]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = $this->qrisPayment($fixture['trx'], 100000);

        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '100000']);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(45000, (int) $entries->where('kode_akun', '412')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(55000, (int) $entries->where('kode_akun', '212')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame('Pendapatan Jasa Konsultasi', $entries->firstWhere('kode_akun', '412')->keterangan);
        $this->assertSame('Utang Jasa Dokter', $entries->firstWhere('kode_akun', '212')->keterangan);
        $this->assertSame(0, $entries->where('kode_akun', '511')->count());
        $this->assertSame(100000, (int) $entries->where('kode_akun', '113')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '521')->count());
    }

    public function test_qris_mixed_global_discount_allocates_before_consultation_split(): void
    {
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 50000, 'subtotal' => 50000]);
        DetailTransaksi::create([
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'satuan_snapshot' => 'layanan',
            'qty' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '412',
            'source' => 'manual',
        ]);
        $fixture['trx']->update(['subtotal' => 150000, 'diskon' => 10, 'total' => 135000]);
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = $this->qrisPayment($fixture['trx'], 135000);

        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '135000']);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(135000, (int) $payment->refresh()->gross_amount);
        $this->assertSame(945, (int) $payment->mdr_amount);
        $this->assertSame(134055, (int) $payment->net_amount);
        $this->assertSame(50000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(36000, (int) $entries->where('kode_akun', '412')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(54000, (int) $entries->where('kode_akun', '212')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(5000, (int) $entries->where('kode_akun', '414')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(134055, (int) $entries->where('kode_akun', '113')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(945, (int) $entries->where('kode_akun', '521')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame((int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'), (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
    }

    public function test_repeated_midtrans_settlement_callback_does_not_duplicate_qris_journal(): void
    {
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        $payment = $this->qrisPayment($fixture['trx'], 100000);
        $payload = [
            'order_id' => $payment->order_id,
            'transaction_status' => 'settlement',
            'gross_amount' => '100000.00',
            'settlement_time' => '2027-02-03 14:25:30',
            'transaction_id' => 'MID-QRIS-REPEAT',
        ];

        app(MidtransWebhookService::class)->handle($payload);
        $firstCount = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->count();
        app(MidtransWebhookService::class)->handle($payload);

        $this->assertGreaterThan(0, $firstCount);
        $this->assertSame($firstCount, JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->count());
    }

    public function test_qris_payout_moves_only_stored_net_amount_to_bank(): void
    {
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        $payment = $this->qrisPayment($fixture['trx'], 100000);
        app(PaymentService::class)->handleMidtransSettlement($payment, [
            'gross_amount' => '100000',
            'settlement_time' => '2027-02-03 14:25:30',
        ]);

        $this->travelTo(now()->setDate(2027, 2, 4)->setTime(9, 10, 11));
        $result = app(SettlementService::class)->markSettled($payment->refresh());
        $entries = JurnalEntry::where('ref_type', 'qris_payout')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame('settled_to_bank', $result->status_pembayaran);
        $this->assertSame(100000, (int) $entries->where('kode_akun', '112')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(100000, (int) $entries->where('kode_akun', '113')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(0, $entries->whereIn('kode_akun', ['411', '412', '212', '521'])->count());
        $this->assertSame('2027-02-04', $entries->first()->tgl_jurnal->toDateString());
        $this->assertSame('2027-02-04 09:10:11', $entries->first()->created_at->toDateTimeString());
        $this->travelBack();
    }

    public function test_qris_payout_after_discounted_mixed_payment_does_not_repeat_customer_allocation(): void
    {
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 100000);
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 50000, 'subtotal' => 50000]);
        DetailTransaksi::create([
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item,
            'satuan_snapshot' => 'layanan',
            'qty' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '412',
            'source' => 'manual',
        ]);
        $fixture['trx']->update(['subtotal' => 150000, 'diskon' => 10, 'total' => 135000]);
        $payment = $this->qrisPayment($fixture['trx'], 135000);
        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '135000']);
        $customerEntries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        app(SettlementService::class)->markSettled($payment->refresh());
        $payoutEntries = JurnalEntry::where('ref_type', 'qris_payout')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(134055, (int) $payment->refresh()->net_amount);
        $this->assertSame(5000, (int) $customerEntries->where('kode_akun', '414')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(134055, (int) $payoutEntries->where('kode_akun', '112')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(134055, (int) $payoutEntries->where('kode_akun', '113')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(2, $payoutEntries->count());
    }

    public function test_repeated_qris_payout_is_idempotent(): void
    {
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        $payment = $this->qrisPayment($fixture['trx'], 100000);
        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '100000']);

        app(SettlementService::class)->markSettled($payment->refresh());
        $firstCount = JurnalEntry::where('ref_type', 'qris_payout')->where('ref_id', $payment->id_pembayaran)->count();
        app(SettlementService::class)->markSettled($payment->refresh());

        $this->assertSame(2, $firstCount);
        $this->assertSame($firstCount, JurnalEntry::where('ref_type', 'qris_payout')->where('ref_id', $payment->id_pembayaran)->count());
    }

    public function test_qris_payout_rejects_unpaid_and_cash_payments(): void
    {
        $fixture = $this->fixture();
        $qris = $this->qrisPayment($fixture['trx'], 100000);
        $this->expectException(RuntimeException::class);
        app(SettlementService::class)->markSettled($qris);
    }

    public function test_qris_payout_rejects_a_cash_payment(): void
    {
        $fixture = $this->fixture();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $cash = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));

        $this->expectException(RuntimeException::class);
        app(SettlementService::class)->markSettled($cash);
    }

    public function test_qris_payout_rejects_missing_net_without_status_or_journal_change(): void
    {
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => 100000, 'subtotal' => 100000]);
        $fixture['trx']->update(['subtotal' => 100000, 'total' => 100000]);
        $payment = $this->qrisPayment($fixture['trx'], 100000);
        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '100000']);
        $payment->update(['net_amount' => 0]);

        try {
            app(SettlementService::class)->markSettled($payment->refresh());
            $this->fail('Expected missing net amount to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('net QRIS', $exception->getMessage());
        }

        $this->assertSame('paid_by_customer', $payment->refresh()->status_pembayaran);
        $this->assertDatabaseCount('jurnal_entries', 2);
        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'qris_payout', 'ref_id' => $payment->id_pembayaran]);
    }

    public function test_qris_payout_route_is_admin_only_and_marks_payment_settled(): void
    {
        $fixture = $this->fixture();
        $payment = $this->prepareQrisForPayout($fixture);
        $route = route('admin.pembayaran.settle-bank', $payment->id_pembayaran);

        $this->post($route)->assertRedirect(route('login'));
        $this->actingAs($fixture['cashier']->user)->post($route)->assertForbidden();

        $this->actingAs($this->user('admin'))
            ->from(route('admin.laporan.penjualan'))
            ->post($route)
            ->assertRedirect(route('admin.laporan.penjualan'));

        $this->assertSame('settled_to_bank', $payment->refresh()->status_pembayaran);
        $this->assertSame(2, JurnalEntry::where('ref_type', 'qris_payout')->where('ref_id', $payment->id_pembayaran)->count());
    }

    public function test_admin_sales_report_shows_payout_action_only_for_eligible_qris(): void
    {
        $eligible = $this->fixture();
        $eligiblePayment = $this->prepareQrisForPayout($eligible);

        $cash = $this->fixture();
        app(TransaksiPostingService::class)->finalize($cash['trx']);
        app(PaymentService::class)->payCash($cash['trx']->id_transaksi, $this->cashTenderFor($cash['trx']->id_transaksi));

        $unpaid = $this->fixture();
        $this->qrisPayment($unpaid['trx'], 2000);

        $invalid = $this->fixture();
        $invalidPayment = $this->prepareQrisForPayout($invalid);
        $invalidPayment->update(['net_amount' => 0]);

        $settled = $this->fixture();
        $settledPayment = $this->prepareQrisForPayout($settled);
        app(SettlementService::class)->markSettled($settledPayment->refresh());

        $response = $this->actingAs($this->user('admin'))->get(route('admin.laporan.penjualan'));
        $html = $response->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'Konfirmasi Dana Masuk'));
        $this->assertStringContainsString(route('admin.pembayaran.settle-bank', $eligiblePayment->id_pembayaran), $html);
        $this->assertStringContainsString('Sudah masuk bank', $html);
        $this->assertStringNotContainsString(route('admin.pembayaran.settle-bank', $settledPayment->id_pembayaran), $html);
    }

    public function test_authoritative_total_excludes_ppn_and_is_persisted_at_finalization(): void
    {
        $fixture = $this->fixture();

        $totals = app(PaymentService::class)->calculateTotals($fixture['trx']->refresh());

        $this->assertSame(2000, $totals['subtotal']);
        $this->assertSame(0, $totals['diskon']);
        $this->assertSame(0, $totals['ppn']);
        $this->assertSame(2000, $totals['total']);

        $finalized = app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $this->assertSame(2000, $finalized->total);
        $this->assertSame(2000, app(PaymentService::class)->calculateTotals($finalized)['total']);
    }

    public function test_historical_revenue_marker_is_lazily_marked_without_reprocessing_stock(): void
    {
        $fixture = $this->fixture();
        $journal = $this->journal('revenue', $fixture['trx']->id_transaksi);

        $result = app(TransaksiPostingService::class)->finalize($fixture['trx']);

        $this->assertNotNull($result->finalized_at);
        $this->assertSame(100, $fixture['item']->refresh()->stok);
        $this->assertDatabaseCount('jurnal_entries', 1);
        $this->assertSame($journal->id, JurnalEntry::where('ref_id', $result->id_transaksi)->value('id'));
    }

    public function test_failed_finalization_rolls_back_stock_and_finalized_marker(): void
    {
        $fixture = $this->fixture();
        $fixture['item']->update(['stok' => 1]);

        $this->expectException(RuntimeException::class);

        try {
            app(TransaksiPostingService::class)->finalize($fixture['trx']);
        } finally {
            $this->assertNull($fixture['trx']->refresh()->finalized_at);
            $this->assertSame(1, $fixture['item']->refresh()->stok);
            $this->assertDatabaseMissing('jurnal_entries', ['ref_id' => $fixture['trx']->id_transaksi]);
        }
    }

    public function test_invoice_uses_the_authoritative_non_ppn_total(): void
    {
        $fixture = $this->fixture();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));

        $this->assertSame(2000, (int) $payment->gross_amount);
        $this->assertSame(2000, (int) $fixture['trx']->refresh()->total);

        $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.transaksi.invoice', $fixture['trx']->id_transaksi))
            ->assertOk()
            ->assertSee('FAKTUR PENJUALAN')
            ->assertSee('No. Faktur')
            ->assertSee($fixture['trx']->no_transaksi)
            ->assertSee('Tunai')
            ->assertSee('Lunas')
            ->assertSee('Total')
            ->assertSee('DUA RIBU RUPIAH')
            ->assertSee('2.000')
            ->assertDontSee('PPN')
            ->assertDontSee('Gross:')
            ->assertDontSee('Fee MDR:')
            ->assertDontSee('Net:');
    }

    public function test_invoice_uses_business_labels_for_qris_and_consultation(): void
    {
        $fixture = $this->fixture();
        Setting::set('apotek_name', 'Apotek Uji');
        Setting::set('apotek_sia', 'SIA-123');
        Setting::set('apotek_address', 'Jl. Uji No. 1');
        Setting::set('apotek_phone', '021-123');
        Setting::set('apoteker_penanggung_jawab_name', 'apt. Uji');
        Setting::set('apoteker_sipa', 'SIPA-123');
        $fixture['doctor']->update(['nomor_izin_praktik' => 'SIP-DOKTER-123']);
        $this->serviceItem('JSA001', 2000);
        $fixture['detail']->update([
            'id_item' => 'JSA001',
            'nama_item_snapshot' => 'KONSULTASI DOKTER',
        ]);
        $fixture['trx']->update(['status_pembayaran' => 'paid']);
        Pembayaran::create([
            'id_pembayaran' => 'PAY-INVOICE-'.$this->nextId(),
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'tgl_pembayaran' => '2026-09-20 10:15:00',
            'metode_pembayaran' => 'qris',
            'status_pembayaran' => 'settled_to_bank',
            'gross_amount' => 2000,
            'fee_mdr' => 14,
            'net_amount' => 1986,
            'order_id' => 'ORD-INTERNAL-1',
            'gateway_transaction_id' => 'GATEWAY-INTERNAL-1',
        ]);

        $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.transaksi.invoice', $fixture['trx']->id_transaksi))
            ->assertOk()
            ->assertSee('Apotek Uji')
            ->assertSee('SIA: SIA-123')
            ->assertSee('Jl. Uji No. 1')
            ->assertSee('021-123')
            ->assertSee('apt. Uji')
            ->assertSee('SIPA: SIPA-123')
            ->assertSee('Kepada:')
            ->assertDontSee('IDENTITAS')
            ->assertSee($fixture['patient']->nama_pasien)
            ->assertSee($fixture['cashier']->user->name)
            ->assertSee($fixture['doctor']->user->name)
            ->assertSee('Konsultasi dengan '.$fixture['doctor']->user->name)
            ->assertSee('SIP: SIP-DOKTER-123')
            ->assertSee('QRIS')
            ->assertSee('Lunas')
            ->assertSee('20-09-2026 10:15')
            ->assertDontSee('ORD-INTERNAL-1')
            ->assertDontSee('GATEWAY-INTERNAL-1')
            ->assertDontSee('STRA')
            ->assertDontSee('Jam Operasional')
            ->assertDontSee('Fee MDR')
            ->assertDontSee('Gross:')
            ->assertDontSee('Net:');
    }

    public function test_indonesian_invoice_amount_formatter_handles_zero(): void
    {
        $this->assertSame('NOL RUPIAH', IndonesianNumberToWords::rupiah(0));
        $this->assertSame(
            'TIGA RATUS TIGA PULUH ENAM RIBU ENAM PULUH RUPIAH',
            IndonesianNumberToWords::rupiah(336060),
        );
    }

    public function test_invoice_hides_doctor_sip_when_not_configured(): void
    {
        $fixture = $this->fixture();
        $this->serviceItem('JSA001', 2000);
        $fixture['detail']->update([
            'id_item' => 'JSA001',
            'nama_item_snapshot' => 'KONSULTASI DOKTER',
        ]);

        $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.transaksi.invoice', $fixture['trx']->id_transaksi))
            ->assertOk()
            ->assertSee('Kepada:')
            ->assertSee('Konsultasi dengan '.$fixture['doctor']->user->name)
            ->assertDontSee('SIP:');
    }

    #[DataProvider('unauthorizedActors')]
    public function test_unauthorized_actor_cannot_mutate_or_finalize(?string $role, string $status): void
    {
        $fixture = $this->fixture();
        $request = $this;
        if ($role !== null) {
            $request = $this->actingAs($this->user($role, $status));
        }

        $response = $request->post(route('kasir.transaksi.finalize', $fixture['trx']->id_transaksi));
        $role === null || $status === 'inactive'
            ? $response->assertRedirect(route('login'))
            : $response->assertForbidden();

        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'revenue', 'ref_id' => $fixture['trx']->id_transaksi]);
        $this->assertSame(100, $fixture['item']->refresh()->stok);
    }

    public static function unauthorizedActors(): array
    {
        return [
            'guest' => [null, 'active'],
            'doctor' => ['dokter', 'active'],
            'admin' => ['admin', 'active'],
            'inactive cashier' => ['kasir', 'inactive'],
        ];
    }

    public function test_active_cashier_can_edit_draft_and_finalize(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.qty', [$fixture['trx']->id_transaksi, $fixture['detail']->id_detail]), ['qty' => 1])
            ->assertRedirect();
        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.transaksi.finalize', $fixture['trx']->id_transaksi))
            ->assertOk();

        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'revenue', 'ref_id' => $fixture['trx']->id_transaksi]);
        $this->assertSame(99, $fixture['item']->refresh()->stok);
    }

    public function test_doctor_fee_settlement_uses_paid_payment_liability_for_selected_month_and_cash(): void
    {
        $this->travelTo('2026-10-15 10:00:00');
        $fixture = $this->fixture();
        $payment = Pembayaran::create([
            'id_pembayaran' => 'PAY-FEE-'.$this->nextId(),
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'metode_pembayaran' => 'cash',
            'status_pembayaran' => 'paid_by_customer',
            'gross_amount' => 2000,
            'tgl_pembayaran' => '2026-10-02 09:00:00',
        ]);
        JurnalEntry::insert([
            ['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 1200, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '111', 'posisi_dr_cr' => 'D', 'nominal' => 2000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $result = app(\App\Services\DoctorFeeSettlementService::class)->settle($fixture['doctor']->id_dokter, 2026, 10, 'cash');

        $this->assertSame(1200, $result['amount']);
        $this->assertDatabaseHas('jurnal_entries', ['ref_type' => 'doctor_fee_settlement', 'kode_akun' => '212', 'posisi_dr_cr' => 'D', 'nominal' => 1200]);
        $this->assertDatabaseHas('jurnal_entries', ['ref_type' => 'doctor_fee_settlement', 'kode_akun' => '111', 'posisi_dr_cr' => 'K', 'nominal' => 1200]);
        $this->assertSame(0, app(\App\Services\DoctorFeeSettlementService::class)->currentPayableForPeriod($fixture['doctor']->id_dokter, 2026, 10));
        $this->travelBack();
    }

    public function test_doctor_fee_settlement_is_month_based_and_ignores_legacy_liabilities(): void
    {
        $this->travelTo('2026-10-15 10:00:00');
        $fixture = $this->fixture();
        $payment = Pembayaran::create([
            'id_pembayaran' => 'PAY-PERIOD-'.$this->nextId(),
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'metode_pembayaran' => 'qris',
            'status_pembayaran' => 'paid_by_customer',
            'gross_amount' => 2000,
            'tgl_pembayaran' => '2026-10-02 09:00:00',
        ]);
        JurnalEntry::insert([
            ['tgl_jurnal' => '2026-09-30', 'ref_type' => 'revenue', 'ref_id' => $fixture['trx']->id_transaksi, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 9000, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 1500, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '111', 'posisi_dr_cr' => 'D', 'nominal' => 2000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $service = app(\App\Services\DoctorFeeSettlementService::class);
        $this->assertSame(0, $service->currentPayableForPeriod($fixture['doctor']->id_dokter, 2026, 9));
        $this->assertSame(1500, $service->currentPayableForPeriod($fixture['doctor']->id_dokter, 2026, 10));
        $service->settle($fixture['doctor']->id_dokter, 2026, 10, 'bank');
        $this->assertDatabaseHas('jurnal_entries', ['ref_type' => 'doctor_fee_settlement', 'kode_akun' => '112', 'posisi_dr_cr' => 'K', 'nominal' => 1500]);
        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'doctor_fee_settlement', 'kode_akun' => '111', 'posisi_dr_cr' => 'K', 'nominal' => 1500]);
        $this->travelBack();
    }

    public function test_doctor_fee_settlement_is_idempotent_when_source_changes(): void
    {
        $fixture = $this->fixture();
        $payment = Pembayaran::create([
            'id_pembayaran' => 'PAY-REPEAT-'.$this->nextId(),
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'metode_pembayaran' => 'cash',
            'status_pembayaran' => 'paid_by_customer',
            'gross_amount' => 2000,
            'tgl_pembayaran' => now(),
        ]);
        JurnalEntry::insert([
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 800, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '111', 'posisi_dr_cr' => 'D', 'nominal' => 2000, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $service = app(\App\Services\DoctorFeeSettlementService::class);
        $first = $service->settle($fixture['doctor']->id_dokter, now()->year, now()->month, 'cash');
        $second = $service->settle($fixture['doctor']->id_dokter, now()->year, now()->month, 'bank');
        $this->assertSame(800, $first['amount']);
        $this->assertTrue($second['already_exists']);
        $this->assertSame(2, JurnalEntry::where('ref_type', 'doctor_fee_settlement')->count());
    }

    public function test_doctor_fee_settlement_endpoint_is_admin_only(): void
    {
        $fixture = $this->fixture();
        $payload = ['doctor_id' => $fixture['doctor']->id_dokter, 'year' => now()->year, 'month' => now()->month, 'source' => 'cash'];

        $this->actingAs($fixture['cashier']->user)
            ->post(route('admin.laporan.jasa-dokter.cairkan'), $payload)
            ->assertForbidden();

        $this->post(route('admin.laporan.jasa-dokter.cairkan'), $payload)
            ->assertForbidden();

        $this->actingAs($this->user('admin'))
            ->post(route('admin.laporan.jasa-dokter.cairkan'), $payload)
            ->assertRedirect();
    }

    public function test_unpaid_transaction_has_no_current_doctor_payable(): void
    {
        $fixture = $this->fixture();

        $this->assertSame(0, app(\App\Services\DoctorFeeSettlementService::class)
            ->currentPayableForPeriod($fixture['doctor']->id_dokter, now()->year, now()->month));
    }

    public function test_doctor_settlement_is_scoped_to_one_doctor(): void
    {
        $first = $this->fixture();
        $second = $this->fixture();
        foreach ([$first, $second] as $fixture) {
            $payment = Pembayaran::create([
                'id_pembayaran' => 'PAY-MULTI-'.$this->nextId(),
                'id_transaksi' => $fixture['trx']->id_transaksi,
                'metode_pembayaran' => 'cash',
                'status_pembayaran' => 'paid_by_customer',
                'gross_amount' => 2000,
                'tgl_pembayaran' => now(),
            ]);
            JurnalEntry::insert([
                ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 700, 'created_at' => now(), 'updated_at' => now()],
                ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '111', 'posisi_dr_cr' => 'D', 'nominal' => 2000, 'created_at' => now(), 'updated_at' => now()],
            ]);
        }
        $service = app(\App\Services\DoctorFeeSettlementService::class);
        $service->settle($first['doctor']->id_dokter, now()->year, now()->month, 'cash');
        $this->assertSame(700, $service->currentPayableForPeriod($second['doctor']->id_dokter, now()->year, now()->month));
    }

    public function test_admin_doctor_honor_report_uses_current_payment_liability_and_pdf_shape(): void
    {
        $fixture = $this->fixture();
        $payment = Pembayaran::create([
            'id_pembayaran' => 'PAY-REPORT-'.$this->nextId(),
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'metode_pembayaran' => 'cash',
            'status_pembayaran' => 'paid_by_customer',
            'gross_amount' => 2000,
            'tgl_pembayaran' => now(),
        ]);
        JurnalEntry::insert([
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'revenue', 'ref_id' => $fixture['trx']->id_transaksi, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 9000, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 1200, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $admin = $this->user('admin');
        $this->actingAs($admin)->get(route('admin.laporan.jasa-dokter', ['year' => now()->year, 'month' => now()->month]))
            ->assertOk()->assertSee('Honor Timbul')->assertSee('1.200')->assertDontSee('9.000');
        $this->actingAs($admin)->get(route('admin.laporan.jasa-dokter.cetak', ['year' => now()->year, 'month' => now()->month]))
            ->assertOk();
        $this->actingAs($admin)->get(route('admin.laporan.jasa-dokter', ['year' => now()->year, 'month' => now()->month]))
            ->assertSee('Bayar Honor Bulan Ini');
    }

    public function test_general_journal_filter_uses_compact_payment_labels(): void
    {
        $fixture = $this->fixture();
        JurnalEntry::insert([
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'doctor_fee_settlement', 'ref_id' => 'PAYFEE-TEST', 'kode_akun' => '212', 'posisi_dr_cr' => 'D', 'nominal' => 500, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'doctor_fee_settlement', 'ref_id' => 'PAYFEE-TEST', 'kode_akun' => '111', 'posisi_dr_cr' => 'K', 'nominal' => 500, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $response = $this->actingAs($this->user('admin'))->get(route('admin.laporan.jurnal-umum'));
        $html = $response->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'value="doctor_fee_settlement"'));
        $this->assertSame(2, substr_count($html, 'value="qris_payout"'));
        $this->assertStringContainsString('Pencairan QRIS ke Bank', $html);
        $this->assertStringNotContainsString('<option value="payment"', $html);
        $this->assertStringContainsString('Pembayaran Honor Dokter', $html);
    }

    public function test_general_journal_qris_payout_filter_returns_only_payout_groups(): void
    {
        $fixture = $this->fixture();
        JurnalEntry::insert([
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'qris_payout', 'ref_id' => 'PAY-QRIS-FILTER', 'kode_akun' => '112', 'posisi_dr_cr' => 'D', 'nominal' => 900, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'qris_payout', 'ref_id' => 'PAY-QRIS-FILTER', 'kode_akun' => '113', 'posisi_dr_cr' => 'K', 'nominal' => 900, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'doctor_fee_settlement', 'ref_id' => 'PAYFEE-FILTER', 'kode_akun' => '212', 'posisi_dr_cr' => 'D', 'nominal' => 500, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'doctor_fee_settlement', 'ref_id' => 'PAYFEE-FILTER', 'kode_akun' => '111', 'posisi_dr_cr' => 'K', 'nominal' => 500, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $html = $this->actingAs($this->user('admin'))
            ->get(route('admin.laporan.jurnal-umum', ['ref_type' => 'qris_payout']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('PAY-QRIS-FILTER', $html);
        $this->assertStringNotContainsString('PAYFEE-FILTER', $html);
    }

    public function test_general_journal_payment_detail_is_business_traceable(): void
    {
        $fixture = $this->fixture();
        $payment = Pembayaran::create([
            'id_pembayaran' => 'PAY-JOURNAL-'.$this->nextId(),
            'id_transaksi' => $fixture['trx']->id_transaksi,
            'tgl_pembayaran' => '2026-09-20 10:15:00',
            'metode_pembayaran' => 'cash',
            'status_pembayaran' => 'paid_by_customer',
            'gross_amount' => 2000,
        ]);

        app(PaymentJournalService::class)->postCustomerPayment($payment);

        $html = $this->actingAs($this->user('admin'))
            ->get(route('admin.laporan.jurnal-umum'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Penjualan', $html);
        $this->assertMatchesRegularExpression('/Referensi Utama<\/div>\s*<div[^>]*>TRX-\d{6}<\/div>/', $html);
        $this->assertStringNotContainsString('ORD-', $html);
        $this->assertStringContainsString(e($fixture['patient']->nama_pasien), $html);
        $this->assertStringContainsString(e($fixture['doctor']->user->name), $html);
        $this->assertStringContainsString($fixture['trx']->no_transaksi, $html);
        $this->assertStringContainsString('Tanggal Pembayaran', $html);
        $this->assertStringContainsString('Tunai', $html);
        $this->assertStringContainsString('Berhasil', $html);
        $this->assertStringContainsString('>Detail</summary>', $html);
        $this->assertStringNotContainsString('<details open', $html);
        $this->assertStringContainsString('Tanggal Transaksi', $html);
        $detailStart = strpos($html, '<details');
        $this->assertNotFalse($detailStart);
        $this->assertGreaterThan($detailStart, strpos($html, 'Pasien:'));
        $this->assertGreaterThan($detailStart, strpos($html, 'Dokter:'));
        $this->assertGreaterThan($detailStart, strpos($html, 'Tanggal Pembayaran:'));
        $this->assertStringNotContainsString('Detail Sistem', $html);
        $this->assertStringNotContainsString('ID Pembayaran', $html);
        $this->assertStringNotContainsString('Gateway ID', $html);
        $this->assertStringNotContainsString('ref_type / ref_id', $html);
        $this->assertStringNotContainsString('Assignment:', $html);

        $this->actingAs($this->user('admin'))
            ->get(route('admin.laporan.jurnal-umum.cetak'))
            ->assertOk();
    }

    public function test_general_journal_discount_description_uses_persisted_facts_without_reallocating(): void
    {
        $fixture = $this->fixture();
        $fixture['trx']->update(['subtotal' => 2000, 'diskon' => 10, 'total' => 1800]);

        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));

        $entries = JurnalEntry::where('ref_type', 'payment')
            ->where('ref_id', Pembayaran::where('id_transaksi', $fixture['trx']->id_transaksi)->value('id_pembayaran'))
            ->orderBy('id')->get();
        $before = $entries->toArray();
        // A mutable master must not change the description or recreate historical allocation.
        $fixture['trx']->detailTransaksis->first()->item->update(['tipe_item' => 'jasa', 'kode_akun_pendapatan' => '412']);
        $html = $this->actingAs($this->user('admin'))
            ->get(route('admin.laporan.jurnal-umum'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Potongan Penjualan', $html);
        $this->assertStringContainsString('Potongan penjualan tercatat', $html);
        $this->assertStringNotContainsString('Diskon Transaksi:', $html);
        $this->assertStringNotContainsString('Alokasi Diskon:', $html);
        $this->assertStringNotContainsString('diskon global', strtolower($html));
        $this->assertStringNotContainsString('dialokasikan:', strtolower($html));

        $this->assertSame($before, JurnalEntry::whereIn('id', $entries->modelKeys())->orderBy('id')->get()->toArray());
        $this->assertSame(1800, (int) $entries->where('kode_akun', '111')->sum('nominal'));
        $this->assertSame(200, (int) $entries->where('kode_akun', '414')->sum('nominal'));
        $this->assertSame(2000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
    }

    public function test_general_journal_payout_and_honor_settlement_show_business_context(): void
    {
        $fixture = $this->fixture();
        $payment = $this->prepareQrisForPayout($fixture, 100000);
        app(\App\Services\SettlementService::class)->markSettled($payment);

        $period = now()->format('Y-m');
        $settlementRef = 'PAYFEE-'.$this->nextId();
        JurnalEntry::insert([
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'doctor_fee_settlement', 'ref_id' => $settlementRef, 'kode_akun' => '212', 'posisi_dr_cr' => 'D', 'nominal' => 1200, 'assignment' => 'doctor_id:'.$fixture['doctor']->id_dokter.'|period:'.$period, 'created_at' => now(), 'updated_at' => now()],
            ['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'doctor_fee_settlement', 'ref_id' => $settlementRef, 'kode_akun' => '112', 'posisi_dr_cr' => 'K', 'nominal' => 1200, 'assignment' => 'doctor_id:'.$fixture['doctor']->id_dokter.'|period:'.$period, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $html = $this->actingAs($this->user('admin'))
            ->get(route('admin.laporan.jurnal-umum'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Pencairan QRIS ke Bank', $html);
        $this->assertStringContainsString('Dana Masuk Bank', $html);
        $this->assertStringContainsString('Dana QRIS dalam Settlement → Bank', $html);
        $this->assertStringContainsString('Pembayaran Honor Dokter', $html);
        $this->assertStringContainsString($fixture['doctor']->user->name, $html);
        $this->assertStringContainsString('Bank', $html);
        $this->assertStringContainsString('Sudah Dibayar', $html);
        $this->assertStringContainsString($settlementRef, $html);
        $this->assertGreaterThanOrEqual(3, substr_count($html, '>Detail</summary>'));
    }

    #[DataProvider('r0FinalizedMutations')]
    public function test_r0_finalized_cart_rejects_crafted_mutations(string $operation, string $state): void
    {
        $fixture = $this->fixture(withRme: $operation !== 'identity');
        $prescription = new \App\Models\EResep([
            'id_eresep' => 'ERSP-R0', 'id_rme' => $fixture['rme']?->id_rme,
            'id_pasien' => $fixture['patient']->id_pasien,
        ]);
        $prescription->status_eresep = 'final';
        $prescription->source = $fixture['rme'] ? 'internal' : 'external';
        $prescription->save();
        $eItem = \App\Models\EResepItem::create([
            'id_eresep' => $prescription->id_eresep, 'id_item' => $fixture['item']->id_item,
            'qty' => 2, 'nama_item_snapshot' => 'Obat resep', 'satuan_snapshot' => 'tablet',
        ]);
        $fixture['trx']->update(['id_eresep' => $prescription->id_eresep]);
        $fixture['detail']->update(['source' => 'eresep', 'eresep_item_id' => $eItem->id]);
        $otherPrescription = new \App\Models\EResep(['id_eresep' => 'ERSP-OTHER', 'id_pasien' => $fixture['patient']->id_pasien]);
        $otherPrescription->status_eresep = 'final';
        $otherPrescription->source = 'external';
        $otherPrescription->save();
        $otherItem = \App\Models\EResepItem::create([
            'id_eresep' => $otherPrescription->id_eresep, 'id_item' => $fixture['item']->id_item, 'qty' => 1,
        ]);
        // Exercise dormant controller actions without adding production routes.
        \Illuminate\Support\Facades\Route::middleware(['web', 'auth', 'role:kasir'])->group(function () {
            foreach (['attachRme', 'attachEresep', 'copyEresepToTransaksi', 'addEresepItem'] as $method) {
                \Illuminate\Support\Facades\Route::post('/r0/'.$method.'/{id_transaksi}', [\App\Http\Controllers\Kasir\KasirPosController::class, $method])->name('r0.'.$method);
            }
            \Illuminate\Support\Facades\Route::post('/r0/remove/{id_transaksi}/{id_detail}', [\App\Http\Controllers\Kasir\KasirPosController::class, 'removeEresepItem'])->name('r0.remove');
        });
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
        if ($operation === 'identity') {
            $prescription->id_pasien = null;
            $prescription->save();
            $fixture['trx']->update(['id_pasien' => null, 'id_dokter' => null]);
        }
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        if ($state === 'qris') {
            $this->payment($fixture['trx'], 'unpaid');
        } elseif ($state === 'pending') {
            $fixture['trx']->update(['status_pembayaran' => 'pending']);
        } elseif ($state === 'paid') {
            app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        }
        $id = $fixture['trx']->id_transaksi;
        $detailId = $fixture['detail']->id_detail;
        $before = $this->r0Snapshot($fixture);
        $this->actingAs($fixture['cashier']->user);
        $response = match ($operation) {
            'add' => $this->post(route('kasir.pos.items.add', $id), ['id_item' => $fixture['item']->id_item]),
            'remove' => $this->post(route('kasir.pos.items.remove', [$id, $detailId])),
            'quantity' => $this->post(route('kasir.pos.items.qty', [$id, $detailId]), ['qty' => 9]),
            'unit' => $this->post(route('kasir.pos.items.unit', [$id, $detailId]), ['satuan' => 'tablet']),
            'discount' => $this->post(route('kasir.pos.transaksi.discount', $id), ['discount_percent' => 40]),
            'identity' => $this->post(route('kasir.pos.transaksi.identity', $id), ['id_pasien' => $fixture['patient']->id_pasien, 'id_dokter' => $fixture['doctor']->id_dokter]),
            'rme' => $this->post(route('r0.attachRme', $id), ['id_rme' => $fixture['rme']->id_rme]),
            'attach' => $this->post(route('r0.attachEresep', $id), ['id_eresep' => $otherPrescription->id_eresep, 'selected_item_ids' => [$otherItem->id]]),
            'copy' => $this->post(route('r0.copyEresepToTransaksi', $id)),
            'prescription-add' => $this->post(route('r0.addEresepItem', $id), ['id_item' => $fixture['item']->id_item]),
            'prescription-remove' => $this->post(route('r0.remove', [$id, $detailId])),
            'delete' => $this->delete(route('kasir.pos.transaksi.destroy', $id)),
            'bulk-delete' => $this->postJson(route('kasir.riwayat.bulk-delete'), ['ids' => [$id]]),
        };
        if ($operation === 'discount') {
            $response->assertRedirect()->assertSessionHasErrors('transaksi');
        } else {
            $response->assertStatus($operation === 'bulk-delete' ? 422 : 409);
        }
        $this->assertSame($before, $this->r0Snapshot($fixture));
        $this->assertSame(98, $fixture['item']->refresh()->stok);
    }

    public static function r0FinalizedMutations(): array
    {
        $cases = [];
        foreach (['unpaid', 'qris', 'pending', 'paid'] as $state) {
            foreach (['add', 'remove', 'quantity', 'unit', 'discount', 'identity', 'rme', 'attach', 'copy', 'prescription-add', 'prescription-remove', 'delete', 'bulk-delete'] as $operation) {
                $cases[$state.' '.$operation] = [$operation, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('r0ServiceMutations')]
    public function test_r0_finalized_services_reload_and_reject_stale_transactions(string $operation): void
    {
        $fixture = $this->fixture();
        $stale = $fixture['trx']->fresh();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $before = $this->r0Snapshot($fixture);
        try {
            match ($operation) {
                'remove' => app(PosCartService::class)->removeEresepDetail($stale, $fixture['detail']->id_detail),
                'draft' => app(PosCartService::class)->ensureEresepDraft($stale),
                'add' => app(PosCartService::class)->addEresepItem($stale, $fixture['item']->id_item),
            };
            $this->fail('A stale model must not bypass finalization.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('difinalisasi', $exception->getMessage());
        }
        $this->assertSame($before, $this->r0Snapshot($fixture));
    }

    public static function r0ServiceMutations(): array
    {
        return [['remove'], ['draft'], ['add']];
    }

    public function test_r0_finalized_visit_reselection_skips_service_and_prescription_reconstruction(): void
    {
        $fixture = $this->fixture();
        $service = $this->serviceItem('JSA001', 200000);
        \App\Models\RmeLayanan::create([
            'id_rme' => $fixture['rme']->id_rme, 'id_item' => $service->id_item,
            'jenis_layanan' => 'konsultasi', 'nama_layanan' => 'Layanan baru', 'qty' => 1, 'tarif' => 200000,
        ]);
        $prescription = new \App\Models\EResep(['id_eresep' => 'ERSP-R0', 'id_rme' => $fixture['rme']->id_rme, 'id_pasien' => $fixture['patient']->id_pasien]);
        $prescription->status_eresep = 'final';
        $prescription->save();
        \App\Models\EResepItem::create(['id_eresep' => $prescription->id_eresep, 'id_item' => $fixture['item']->id_item, 'qty' => 5]);
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $fixture['item']->update(['harga_default' => 9999]);
        $before = $this->r0Snapshot($fixture);
        $this->actingAs($fixture['cashier']->user)->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]))->assertSessionHas('pos_warning');
        $this->assertSame($before, $this->r0Snapshot($fixture));
        $this->assertDatabaseCount('transaksi_penjualans', 1);
        $this->get(route('kasir.pos.index', ['trx' => $fixture['trx']->id_transaksi]))->assertOk()->assertViewHas('isLocked', true);
    }

    public function test_r0_finalized_identity_service_rejects_inheritance(): void
    {
        $fixture = $this->fixture();
        $stale = $fixture['trx']->fresh();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $before = $this->r0Snapshot($fixture);
        try {
            DB::transaction(fn () => app(\App\Services\TransactionIdentityService::class)->inherit($stale, $fixture['rme']));
            $this->fail('Finalized identity must be immutable.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('difinalisasi', $exception->getMessage());
        }
        $this->assertSame($before, $this->r0Snapshot($fixture));
    }

    public function test_r0_finalized_bulk_deletion_preserves_an_entire_mixed_selection(): void
    {
        $finalized = $this->fixture();
        $draft = $this->fixture();
        app(TransaksiPostingService::class)->finalize($finalized['trx']);
        $before = [$this->r0Snapshot($finalized), $this->r0Snapshot($draft)];
        $this->actingAs($finalized['cashier']->user)->postJson(route('kasir.riwayat.bulk-delete'), ['ids' => [$draft['trx']->id_transaksi, $finalized['trx']->id_transaksi]])->assertStatus(422);
        $this->assertSame($before, [$this->r0Snapshot($finalized), $this->r0Snapshot($draft)]);
    }

    public function test_r0_finalized_guard_keeps_draft_editing_and_deletion_available(): void
    {
        $fixture = $this->fixture(withRme: false);
        $id = $fixture['trx']->id_transaksi;
        $this->actingAs($fixture['cashier']->user);
        $this->post(route('kasir.pos.items.add', $id), ['id_item' => $fixture['item']->id_item])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('kasir.pos.items.qty', [$id, $fixture['detail']->id_detail]), ['qty' => 4])->assertRedirect()->assertSessionHasNoErrors();
        // Unit changes are restricted to the verified manual-selling whitelist.
        $this->post(route('kasir.pos.items.unit', [$id, $fixture['detail']->id_detail]), ['satuan' => 'tablet'])->assertRedirect()->assertSessionHasErrors('items');
        $this->app['session']->forget('errors');
        $this->post(route('kasir.pos.transaksi.discount', $id), ['discount_percent' => 10])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('kasir.pos.transaksi.identity', $id), ['id_pasien' => $fixture['patient']->id_pasien, 'id_dokter' => $fixture['doctor']->id_dokter])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(3600, $fixture['trx']->refresh()->total);
        $this->assertSame(100, $fixture['item']->refresh()->stok);
        $this->deleteJson(route('kasir.pos.transaksi.destroy', $id))->assertOk();
        $this->assertNull($fixture['trx']->fresh());
    }

    public function test_r0_finalized_cash_retry_preserves_stock_and_cart(): void
    {
        $fixture = $this->fixture();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $payment = app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        $before = $this->r0Snapshot($fixture);
        $this->assertSame($payment->id_pembayaran, app(PaymentService::class)->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi))->id_pembayaran);
        $this->assertSame($before, $this->r0Snapshot($fixture));
        $this->assertSame(98, $fixture['item']->refresh()->stok);
    }

    public function test_r0_finalized_failure_rolls_back_stock_already_deducted_for_another_item(): void
    {
        $fixture = $this->fixture();
        $shortItem = $this->item();
        $shortItem->update(['stok' => 0]);
        DetailTransaksi::create([
            'id_transaksi' => $fixture['trx']->id_transaksi, 'id_item' => $shortItem->id_item,
            'nama_item_snapshot' => $shortItem->nama_item, 'satuan_snapshot' => 'tablet',
            'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000,
            'kode_akun_pendapatan' => '411', 'source' => 'manual',
        ]);
        $before = $this->r0Snapshot($fixture);
        try {
            app(TransaksiPostingService::class)->finalize($fixture['trx']);
            $this->fail('Insufficient stock must roll back the entire finalization.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Stok tidak cukup', $exception->getMessage());
        }
        $this->assertSame($before, $this->r0Snapshot($fixture));
        $this->assertSame(100, $fixture['item']->refresh()->stok);
        $this->assertNull($fixture['trx']->fresh()->finalized_at);
    }

    public function test_r0_finalized_totals_helper_rejects_a_stale_transaction(): void
    {
        $fixture = $this->fixture();
        $stale = $fixture['trx']->fresh();
        app(TransaksiPostingService::class)->finalize($fixture['trx']);
        $before = $this->r0Snapshot($fixture);
        $method = new \ReflectionMethod(\App\Http\Controllers\Kasir\KasirPosController::class, 'refreshTotals');
        try {
            $method->invoke(app(\App\Http\Controllers\Kasir\KasirPosController::class), $stale);
            $this->fail('Totals must not be persisted after finalization.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('difinalisasi', $exception->getMessage());
        }
        $this->assertSame($before, $this->r0Snapshot($fixture));
    }

    private function r0Snapshot(array $fixture): array
    {
        return [
            ...$this->snapshot($fixture),
            'allStocks' => Item::orderBy('id_item')->pluck('stok', 'id_item')->all(),
            'allJournals' => JurnalEntry::orderBy('id')->get()->toArray(),
            'clinical' => [\App\Models\EResep::orderBy('id_eresep')->get()->toArray(), \App\Models\EResepItem::orderBy('id')->get()->toArray()],
        ];
    }

    #[DataProvider('r0AccountingCases')]
    public function test_r0_accounting_discount_is_represented_once(string $method, array $components, int $discount, array $expectedCredits, int $expectedContra, int $expectedPayment): void
    {
        $fixture = $this->fixture();
        Setting::set('doctor_fee_percent', 60);
        $fixture['detail']->delete();
        foreach ($components as $type => $amount) {
            $item = match ($type) {
                'medicine' => $fixture['item'],
                'treatment' => $this->treatmentItem('JSA002', $amount),
                'wound' => $this->treatmentItem('JSA003', $amount),
                'injection' => $this->treatmentItem('JSA004', $amount),
                'consultation' => $this->serviceItem('JSA001', $amount),
                'other' => $this->serviceItem('JSA002', $amount, '413'),
                'material', 'gloves' => app(\App\Services\Kasir\ItemService::class)->create(['nama_item' => $type === 'material' ? 'Masker Nebulizer Dewasa' : 'Sarung Tangan Medis', 'tipe_item' => 'lainnya', 'harga_default' => $amount, 'stok' => 100, 'satuan' => 'unit'], true, true),
            };
            DetailTransaksi::create([
                'id_transaksi' => $fixture['trx']->id_transaksi, 'id_item' => $item->id_item,
                'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => $item->satuan,
                'qty' => 1, 'harga_satuan' => $amount, 'subtotal' => $amount,
                'kode_akun_pendapatan' => $item->kode_akun_pendapatan, 'source' => 'manual',
            ]);
        }
        $fixture['trx']->update(['diskon' => $discount]);
        $service = app(PaymentService::class);
        if ($method === 'cash') {
            $payment = $service->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        } else {
            config(['midtrans.fake' => true]);
            $payment = $service->payQris($fixture['trx']->id_transaksi);
            $this->assertDatabaseCount('jurnal_entries', 0);
            app(MidtransWebhookService::class)->handle(['order_id' => $payment->order_id, 'transaction_status' => 'settlement', 'gross_amount' => (string) $expectedPayment]);
        }
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame($expectedCredits, $entries->where('posisi_dr_cr', 'K')->sortBy('kode_akun')->pluck('nominal', 'kode_akun')->map(fn ($amount) => (int) $amount)->all());
        $this->assertSame($expectedContra, (int) $entries->where('kode_akun', '414')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame($expectedPayment, (int) $payment->refresh()->gross_amount);
        $this->assertSame((int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'), (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(0, app(PaymentService::class)->calculateTotals($fixture['trx']->fresh())['ppn']);
        $expectedDebits = ['414' => $expectedContra];
        if ($method === 'cash') {
            $expectedDebits['111'] = $expectedPayment;
        } else {
            $mdr = $expectedPayment <= 100000 ? 0 : (int) round($expectedPayment * 0.007);
            $expectedDebits['113'] = $expectedPayment - $mdr;
            $expectedDebits['521'] = $mdr;
        }
        $expectedDebits = array_filter($expectedDebits);
        ksort($expectedDebits);
        $this->assertSame($expectedDebits, $entries->where('posisi_dr_cr', 'D')->sortBy('kode_akun')->pluck('nominal', 'kode_akun')->map(fn ($amount) => (int) $amount)->all());
        $before = $this->r0Snapshot($fixture);
        if ($method === 'cash') {
            $service->payCash($fixture['trx']->id_transaksi, $this->cashTenderFor($fixture['trx']->id_transaksi));
        } else {
            app(MidtransWebhookService::class)->handle(['order_id' => $payment->order_id, 'transaction_status' => 'settlement', 'gross_amount' => (string) $expectedPayment]);
        }
        $this->assertSame($before, $this->r0Snapshot($fixture));
    }

    public static function r0AccountingCases(): array
    {
        $scenarios = [
            'nebulizer only' => [['treatment' => 35000], 0, ['418' => 35000], 0, 35000],
            'wound care only' => [['wound' => 50000], 0, ['418' => 50000], 0, 50000],
            'injection only' => [['injection' => 25000], 0, ['418' => 25000], 0, 25000],
            'consultation treatment materials' => [['consultation' => 200000, 'treatment' => 35000, 'material' => 15000, 'gloves' => 1500], 0, ['212' => 120000, '412' => 80000, '417' => 16500, '418' => 35000], 0, 251500],
            'discount consultation treatment materials' => [['consultation' => 200000, 'treatment' => 35000, 'material' => 15000, 'gloves' => 1500], 10, ['212' => 108000, '412' => 72000, '417' => 16500, '418' => 35000], 5150, 226350],
            'masker and gloves' => [['material' => 10000, 'gloves' => 5000], 0, ['417' => 15000], 0, 15000],
            'medicine' => [['medicine' => 100000], 10, ['411' => 100000], 10000, 90000],
            'consultation' => [['consultation' => 100000], 10, ['212' => 54000, '412' => 36000], 0, 90000],
            'other jasa' => [['other' => 100000], 10, ['413' => 100000], 10000, 90000],
            'lainnya' => [['material' => 100000], 10, ['417' => 100000], 10000, 90000],
            'mixed' => [['medicine' => 100000, 'consultation' => 100000, 'other' => 100000, 'material' => 100000], 10, ['212' => 54000, '411' => 100000, '412' => 36000, '413' => 100000, '417' => 100000], 30000, 360000],
            'zero discount' => [['medicine' => 100000, 'consultation' => 100000, 'other' => 100000, 'material' => 100000], 0, ['212' => 60000, '411' => 100000, '412' => 40000, '413' => 100000, '417' => 100000], 0, 400000],
            'rounding remainder' => [['medicine' => 100001, 'consultation' => 99999, 'other' => 10000, 'material' => 5000], 7, ['212' => 55800, '411' => 100001, '412' => 37200, '413' => 10000, '417' => 5000], 8051, 199950],
            'reported defect' => [['medicine' => 100000, 'other' => 10000], 10, ['411' => 100000, '413' => 10000], 11000, 99000],
        ];
        $cases = [];
        foreach (['cash', 'qris'] as $method) {
            foreach ($scenarios as $name => $arguments) {
                $cases[$method.' '.$name] = [$method, ...$arguments];
            }
        }

        return $cases;
    }

    public function test_r0_qris_reads_cart_after_transaction_lock_and_reuses_the_authoritative_attempt(): void
    {
        $fixture = $this->fixture();
        $fixture['detail']->update(['qty' => 3, 'subtotal' => 3000]);
        $fixture['trx']->update(['diskon' => 10]);
        $connection = DB::connection();
        $originalGrammar = $connection->getQueryGrammar();
        $grammar = new class($connection) extends \Illuminate\Database\Query\Grammars\SQLiteGrammar
        {
            public array $reads = [];

            public function compileSelect(\Illuminate\Database\Query\Builder $query)
            {
                $this->reads[] = [$query->from, $query->lock, $query->getConnection()->transactionLevel()];

                return parent::compileSelect($query);
            }
        };
        $connection->setQueryGrammar($grammar);
        $client = Mockery::mock(MidtransHttpClient::class);
        $client->shouldReceive('createSnapTransaction')->once()->withArgs(function (array $payload) use ($fixture) {
            $this->assertSame(2700, $payload['transaction_details']['gross_amount']);
            $this->assertSame(3, $payload['item_details'][0]['quantity']);
            $this->assertSame(-300, $payload['item_details'][1]['price']);
            $this->assertNotNull($fixture['trx']->fresh()->finalized_at);
            $this->actingAs($fixture['cashier']->user)->post(route('kasir.pos.items.qty', [$fixture['trx']->id_transaksi, $fixture['detail']->id_detail]), ['qty' => 9])->assertStatus(409);

            return true;
        })->andReturn(['snap_token' => 'r0-token', 'raw' => ['transaction_id' => 'r0-mid']]);
        $this->app->instance(MidtransHttpClient::class, $client);
        try {
            $first = app(PaymentService::class)->payQris($fixture['trx']->id_transaksi);
            $before = $this->r0Snapshot($fixture);
            $second = app(PaymentService::class)->payQris($fixture['trx']->id_transaksi);
        } finally {
            $connection->setQueryGrammar($originalGrammar);
        }
        $lockedCartRead = collect($grammar->reads)->search(fn ($read) => $read[0] === 'transaksi_penjualans' && $read[1] === true);
        $this->assertNotFalse($lockedCartRead);
        $this->assertGreaterThan(0, $grammar->reads[$lockedCartRead][2]);
        $firstPaymentRead = array_search('pembayarans', array_column($grammar->reads, 0));
        $firstDetailRead = array_search('detail_transaksis', array_column($grammar->reads, 0));
        $this->assertGreaterThan($lockedCartRead, $firstDetailRead);
        $this->assertGreaterThan($lockedCartRead, $firstPaymentRead);
        $this->assertTrue($grammar->reads[$firstPaymentRead][1]);
        $this->assertSame($first->toArray(), $second->toArray());
        $this->assertSame($before, $this->r0Snapshot($fixture));
        $this->assertSame(2700, (int) $second->gross_amount);
        $this->assertSame(97, $fixture['item']->refresh()->stok);
        $this->assertDatabaseCount('pembayarans', 1);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_r0_qris_confirmed_expiry_retry_and_recovery_preserve_finalized_stock_and_cart(): void
    {
        $fixture = $this->fixture();
        config(['midtrans.fake' => true]);
        $service = app(PaymentService::class);
        $first = $service->payQris($fixture['trx']->id_transaksi);
        $cart = $fixture['detail']->fresh()->toArray();
        config(['midtrans.server_key' => 'test-key']);
        Http::fake(fn ($request) => Http::response(['order_id' => rawurldecode(basename(dirname($request->url()))), 'gross_amount' => '2000', 'transaction_status' => str_contains($request->url(), $first->order_id) ? 'expire' : 'settlement'], 200));
        $service->syncQrisStatus($fixture['trx']->id_transaksi);
        $this->assertTrue(app(PosCartService::class)->isLocked($fixture['trx']->fresh()));
        $second = $service->payQris($fixture['trx']->id_transaksi);
        $this->assertNotSame($first->order_id, $second->order_id);
        $this->assertSame(98, $fixture['item']->refresh()->stok);
        config(['midtrans.server_key' => 'test-key']);
        $service->syncQrisStatus($fixture['trx']->id_transaksi);
        $before = $this->r0Snapshot($fixture);
        $service->syncQrisStatus($fixture['trx']->id_transaksi);
        app(MidtransWebhookService::class)->handle(['order_id' => $second->order_id, 'gross_amount' => '2000', 'transaction_status' => 'settlement']);
        $this->assertSame($before, $this->r0Snapshot($fixture));
        $this->assertSame($cart, $fixture['detail']->fresh()->toArray());
        $this->assertSame(98, $fixture['item']->refresh()->stok);
        $this->assertSame($second->id_pembayaran, $service->payQris($fixture['trx']->id_transaksi)->id_pembayaran);
        $this->assertSame($before, $this->r0Snapshot($fixture));
    }

    private function fixture(bool $accounts = true, bool $withRme = true): array
    {
        $this->accounts($accounts);
        $cashier = $this->cashier();
        $doctor = $this->doctor();
        $patient = $this->patient();
        $rme = null;
        if ($withRme) {
            $rme = Rme::create([
                'id_rme' => 'RME-'.$this->nextId(),
                'id_pasien' => $patient->id_pasien,
                'id_dokter' => $doctor->id_dokter,
                'tgl_kunjungan' => now()->toDateString(),
                'status_rme' => Rme::STATUS_FINAL,
            ]);
        }
        $item = $this->item();
        $id = 'TRX-'.$this->nextId();
        $trx = TransaksiPenjualan::create([
            'id_transaksi' => $id,
            'no_transaksi' => $id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'id_kasir' => $cashier->id_kasir,
            'id_rme' => $rme?->id_rme,
            'tgl_transaksi' => now()->toDateString(),
            'subtotal' => 2000,
            'diskon' => 0,
            'total' => 2000,
            'status_pembayaran' => 'unpaid',
        ]);
        $detail = DetailTransaksi::create([
            'id_transaksi' => $trx->id_transaksi,
            'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item,
            'satuan_snapshot' => 'tablet',
            'qty' => 2,
            'harga_satuan' => 1000,
            'subtotal' => 2000,
            'kode_akun_pendapatan' => '411',
            'source' => 'manual',
        ]);

        return compact('cashier', 'doctor', 'patient', 'rme', 'item', 'trx', 'detail');
    }

    private function accounts(bool $complete): void
    {
        $accounts = [
            '111' => 'Kas / Bank',
            '112' => 'Bank',
            '113' => 'Dana QRIS dalam Settlement',
            '411' => 'Penjualan Obat',
            '412' => 'Pendapatan Jasa Konsultasi',
            '413' => 'Pendapatan Jasa Laboratorium',
            '213' => 'PPN Keluaran',
            '212' => 'Utang Jasa Dokter',
            '511' => 'Beban Komisi Dokter',
            '521' => 'Beban MDR QRIS',
            '414' => 'Potongan Penjualan',
        ];
        if (! $complete) {
            unset($accounts['213']);
        }
        foreach ($accounts as $code => $name) {
            DB::table('coas')->insertOrIgnore([
                'kode_akun' => $code,
                'nama_akun' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function item(): Item
    {
        $id = 'ITEM-'.$this->nextId();

        return Item::create([
            'id_item' => $id,
            'nama_item' => 'Obat '.$id,
            'tipe_item' => 'obat',
            'satuan' => 'tablet',
            'harga_default' => 1000,
            'stok' => 100,
            'kode_akun_pendapatan' => '411',
            'is_active' => true,
        ]);
    }

    private function treatmentItem(string $id, int $price): Item
    {
        $item = $this->serviceItem($id, $price);
        $item->update(['nama_item' => \App\Services\MedicalTreatmentRevenueService::ITEMS[$id]]);
        $migration = require database_path('migrations/2026_10_12_020000_classify_medical_treatment_revenue.php');
        $migration->up();
        $this->assertSame('418', $item->refresh()->kode_akun_pendapatan);

        return $item;
    }

    private function serviceItem(string $id, int $price, string $account = '412'): Item
    {
        return Item::create([
            'id_item' => $id,
            'nama_item' => 'KONSULTASI DOKTER',
            'tipe_item' => 'jasa',
            'satuan' => 'layanan',
            'harga_default' => $price,
            'stok' => 0,
            'kode_akun_pendapatan' => $account,
            'is_active' => true,
        ]);
    }

    private function journal(string $type, string $refId): JurnalEntry
    {
        return JurnalEntry::create([
            'tgl_jurnal' => now()->toDateString(),
            'ref_type' => $type,
            'ref_id' => $refId,
            'kode_akun' => '111',
            'posisi_dr_cr' => 'D',
            'nominal' => 2000,
        ]);
    }

    private function payment(TransaksiPenjualan $trx, string $status): Pembayaran
    {
        $payment = new Pembayaran([
            'id_pembayaran' => 'PAY-'.$this->nextId(),
            'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => 'qris',
            'gross_amount' => 2000,
        ]);
        $payment->status_pembayaran = $status;
        $payment->save();

        return $payment;
    }

    private function qrisPayment(TransaksiPenjualan $trx, int $gross): Pembayaran
    {
        return Pembayaran::create([
            'id_pembayaran' => 'QRIS-'.$this->nextId(),
            'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => 'qris',
            'status_pembayaran' => 'unpaid',
            'gross_amount' => $gross,
            'fee_mdr' => 0,
            'net_amount' => 0,
            'order_id' => 'ORDER-'.$this->nextId(),
        ]);
    }

    private function prepareQrisForPayout(array $fixture, int $gross = 100000): Pembayaran
    {
        $fixture['detail']->update(['qty' => 1, 'harga_satuan' => $gross, 'subtotal' => $gross]);
        $fixture['trx']->update(['subtotal' => $gross, 'total' => $gross]);
        $payment = $this->qrisPayment($fixture['trx'], $gross);

        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => (string) $gross]);

        return $payment->refresh();
    }

    private function snapshot(array $fixture): array
    {
        return [
            'transaction' => $fixture['trx']->fresh()?->toArray(),
            'details' => DetailTransaksi::where('id_transaksi', $fixture['trx']->id_transaksi)->orderBy('id_detail')->get()->toArray(),
            'stock' => $fixture['item']->refresh()->stok,
            'payments' => Pembayaran::where('id_transaksi', $fixture['trx']->id_transaksi)->orderBy('id_pembayaran')->get()->toArray(),
            'journals' => JurnalEntry::where('ref_id', $fixture['trx']->id_transaksi)->orderBy('id')->get()->toArray(),
        ];
    }

    private function cashier(): Kasir
    {
        return Kasir::create([
            'id_kasir' => 'KS-'.$this->nextId(),
            'user_id' => $this->user('kasir')->id,
            'shift_jaga' => 1,
        ]);
    }

    private function doctor(): Dokter
    {
        return Dokter::create([
            'id_dokter' => 'DR-'.$this->nextId(),
            'user_id' => $this->user('dokter')->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function patient(): Pasien
    {
        $id = $this->nextId();

        return Pasien::create([
            'id_pasien' => 'PSN-'.$id,
            'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Pasien '.$id,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => $status,
            'email_verified_at' => now(),
        ]);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT);
    }

    private function assertControlDisabled(string $html, string $marker): void
    {
        $this->assertMatchesRegularExpression('/<[^>]*'.preg_quote($marker, '/').'[^>]*\sdisabled(?:\s|>)/s', $html);
    }

    private function assertControlEnabled(string $html, string $marker): void
    {
        $this->assertMatchesRegularExpression('/<[^>]*'.preg_quote($marker, '/').'[^>]*>/s', $html);
        $this->assertDoesNotMatchRegularExpression('/<[^>]*'.preg_quote($marker, '/').'[^>]*\sdisabled(?:\s|>)/s', $html);
    }
}
