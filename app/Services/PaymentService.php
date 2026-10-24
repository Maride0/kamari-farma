<?php

namespace App\Services;

use App\Models\Pembayaran;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use App\Services\TransaksiPostingService;
use App\Services\MidtransWebhookService;

class PaymentService
{
    public function payCash(string $id_transaksi, int $cashAmount): Pembayaran
    {
        return DB::transaction(function () use ($id_transaksi, $cashAmount) {
            $trx = app(ClinicalSaleClaimService::class)->lockTransaction($id_transaksi)->load('detailTransaksis');

            app(ClinicalSaleClaimService::class)->assertOwner($trx);
            if ($trx->detailTransaksis->isEmpty()) {
                throw new RuntimeException('Transaksi harus memiliki minimal 1 detail.');
            }

            // Lock every attempt, including older QRIS orders hidden by a newer row.
            // Match the transaction -> payment lock order used by QRIS callbacks.
            $attempts = Pembayaran::where('id_transaksi', $trx->id_transaksi)
                ->latestAttempt()->lockForUpdate()->get();
            foreach ($attempts->where('metode_pembayaran', 'qris') as $attempt) {
                $status = Pembayaran::normalizeQrisStatus($attempt->status_pembayaran);
                if (! in_array($status, array_merge(Pembayaran::QRIS_TERMINAL, Pembayaran::QRIS_PAID), true)) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
                        'Pembayaran QRIS masih aktif. Cek status QRIS terlebih dahulu sebelum memilih pembayaran tunai.'
                    );
                }
            }

            $totalTagihan = $this->resolveTotalTagihan($trx);
            if ($cashAmount < 0 || $cashAmount < $totalTagihan) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'cash_amount' => 'Jumlah uang yang dibayar kurang dari total transaksi.',
                ]);
            }

            // A confirmed cash payment is the idempotency boundary for this
            // operation. Repeated requests return the existing payment instead
            // of creating another payment and journal event. Calling the
            // journal service here also safely completes a legacy paid-cash row
            // that predates Phase B without creating a duplicate.
            $existingCashPayment = $attempts->first(fn ($payment) => $payment->metode_pembayaran === 'cash'
                && $payment->status_pembayaran === 'paid_by_customer');
            if ($existingCashPayment) {
                $this->ensureFinalized($trx);
                $trx->status_pembayaran = 'paid';
                $trx->save();
                app(InvoiceNumberService::class)->ensureInvoiceNumber($trx);
                app(PaymentJournalService::class)->postCustomerPayment($existingCashPayment);
                $this->ensurePharmacyQueueIfEligible($trx->refresh());

                return $existingCashPayment->refresh();
            }

            if ($trx->status_pembayaran !== 'unpaid'
                || $attempts->contains(fn ($payment) => in_array(Pembayaran::normalizeQrisStatus($payment->status_pembayaran), Pembayaran::QRIS_PAID, true))) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Transaksi sudah memiliki pembayaran berhasil.');
            }

            // Tender and active-order checks precede lifecycle, stock and payment writes.
            $this->ensureFinalized($trx);

            // Never repurpose a QRIS attempt, including failed/expired historical orders.
            $pembayaran = new Pembayaran([
                'id_pembayaran' => $this->generatePembayaranId(),
                'id_transaksi' => $trx->id_transaksi,
            ]);

            $this->setPembayaranField($pembayaran, 'metode_pembayaran', 'cash');
            $this->setPembayaranField($pembayaran, 'gross_amount', $totalTagihan);
            $this->setPembayaranField($pembayaran, 'fee_mdr', 0);
            $this->setPembayaranField($pembayaran, 'net_amount', $totalTagihan);
            $this->setPembayaranField($pembayaran, 'tgl_pembayaran', now());
            $this->setPembayaranField($pembayaran, 'order_id', null);
            $this->setPembayaranField($pembayaran, 'status_pembayaran', 'paid_by_customer');
            $pembayaran->save();

            $trx->status_pembayaran = 'paid';
            $trx->save();

            app(InvoiceNumberService::class)->ensureInvoiceNumber($trx);

            app(PaymentJournalService::class)->postCustomerPayment($pembayaran);
            $this->ensurePharmacyQueueIfEligible($trx->refresh());

            return $pembayaran->refresh();
        });
    }

    public function payQris(string $id_transaksi): Pembayaran
    {
        return DB::transaction(function () use ($id_transaksi) {
            // Match cash/recovery/webhook lock order: transaction before payment.
            // Read the cart only after obtaining the authoritative transaction lock.
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
            $trx->load(['detailTransaksis', 'pasien']);

            app(ClinicalSaleClaimService::class)->assertOwner($trx);
            if ($trx->status_pembayaran !== 'unpaid') {
                $paidQris = Pembayaran::where('id_transaksi', $trx->id_transaksi)
                    ->where('metode_pembayaran', 'qris')
                    ->whereIn('status_pembayaran', ['paid_by_customer', 'settled_to_bank'])
                    ->latestAttempt()->lockForUpdate()->first();
                if ($trx->status_pembayaran === 'paid' && $paidQris) {
                    return $paidQris;
                }
                throw new RuntimeException('Transaksi tidak dapat dibuatkan pembayaran QRIS baru.');
            }

            if ($trx->detailTransaksis->isEmpty()) {
                throw new RuntimeException('Transaksi harus memiliki minimal 1 detail.');
            }

            // Lock every attempt: older active/retired orders must not be hidden
            // by a newer row. Parent locking serializes creation and callbacks.
            $payments = Pembayaran::where('id_transaksi', $trx->id_transaksi)
                ->latestAttempt()->lockForUpdate()->get();
            if ($payments->whereIn('status_pembayaran', Pembayaran::QRIS_PAID)->isNotEmpty()) {
                throw new RuntimeException('Transaksi sudah memiliki pembayaran berhasil. Cek status pembayaran.');
            }
            $attempts = $payments->where('metode_pembayaran', 'qris');
            $active = $attempts->filter(fn ($attempt) => in_array($attempt->status_pembayaran, Pembayaran::QRIS_IN_PROGRESS, true));
            if ($active->isNotEmpty()) {
                $existing = $active->first();
                if ($active->count() === 1 && filled($existing->order_id) && filled($existing->snap_token)) {
                    return $existing; // Continue the same remote session, never replace its identity.
                }
                throw new RuntimeException('QRIS masih menunggu konfirmasi. Gunakan Cek Status QRIS; QRIS baru belum dapat dibuat.');
            }

            foreach ($attempts as $attempt) {
                if (! in_array($attempt->status_pembayaran, Pembayaran::QRIS_TERMINAL, true)) {
                    throw new RuntimeException('Status pembayaran sebelumnya belum dapat dipastikan. Gunakan Cek Status QRIS.');
                }
                // Old expired rows may be unsafe local resets. Recheck the ORIGINAL
                // order, without changing terminal history on a non-success response.
                $remote = $this->validatedQrisStatus($attempt, $trx);
                $status = $remote['transaction_status'];
                if ($status === 'settlement' || ($status === 'capture' && strtolower((string) ($remote['fraud_status'] ?? '')) !== 'challenge')) {
                    return app(MidtransWebhookService::class)->handle($remote)
                        ?? throw new RuntimeException('Pembayaran sebelumnya tidak dapat disinkronkan.');
                }
                if (! in_array($status, ['expire', 'cancel', 'deny', 'failure'], true)) {
                    throw new RuntimeException('QRIS sebelumnya belum dikonfirmasi gagal atau kedaluwarsa oleh Midtrans. Gunakan Cek Status QRIS.');
                }
            }

            $this->ensureFinalized($trx);
            $trx->refresh()->load(['detailTransaksis', 'pasien']);
            $totalTagihan = (int) $this->resolveTotalTagihan($trx);
            // A replacement ALWAYS gets a new row. No historical order_id is reused.
            $pembayaran = new Pembayaran([
                'id_pembayaran' => $this->generatePembayaranId(),
                'id_transaksi' => $trx->id_transaksi,
            ]);

            // Midtrans order_id must be unique per attempt
            $orderId = $this->generateOrderId($trx);

            // Set base fields (do NOT set tgl_pembayaran here)
            $this->setPembayaranField($pembayaran, 'metode_pembayaran', 'qris');
            $this->setPembayaranField($pembayaran, 'gross_amount', $totalTagihan);
            $this->setPembayaranField($pembayaran, 'fee_mdr', 0);
            $this->setPembayaranField($pembayaran, 'net_amount', 0);
            $this->setPembayaranField($pembayaran, 'status_pembayaran', 'unpaid');
            $this->setPembayaranField($pembayaran, 'order_id', $orderId);

            // IMPORTANT: keep tgl_pembayaran NULL until webhook marks paid
            if (Schema::hasColumn('pembayarans', 'tgl_pembayaran')) {
                $pembayaran->tgl_pembayaran = null;
            }

            $pembayaran->save();

            // Build payload for Snap (ensure integers)
            $payload = $this->buildSnapPayload($trx, $orderId, $totalTagihan);

            // Call Midtrans (real or fake depending on config/env)
            $snap = app(MidtransHttpClient::class)->createSnapTransaction($payload);

            $this->setPembayaranField($pembayaran, 'snap_token', $snap['snap_token'] ?? null);
            $this->setPembayaranField($pembayaran, 'gateway_transaction_id', $snap['raw']['transaction_id'] ?? null);

            // Store raw payload if column exists
            if (Schema::hasColumn('pembayarans', 'snap_payload')) {
                $pembayaran->snap_payload = json_encode($snap['raw'] ?? []);
            }

            $pembayaran->save();

            // Transaksi stays unpaid until webhook confirms payment
            $trx->status_pembayaran = 'unpaid';
            $trx->save();

            return $pembayaran->refresh();
        });
    }

    /** Retained compatibility endpoint: terminal-state acknowledgement, never retirement. */
    public function resetPayment(string $id_transaksi): Pembayaran
    {
        return DB::transaction(function () use ($id_transaksi) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
            $payment = Pembayaran::where('id_transaksi', $trx->id_transaksi)
                ->where('metode_pembayaran', 'qris')->latestAttempt()->lockForUpdate()->first();
            if (! $payment) {
                throw new RuntimeException('Pembayaran QRIS tidak ditemukan.');
            }
            if ($trx->status_pembayaran !== 'unpaid'
                || Pembayaran::where('id_transaksi', $trx->id_transaksi)->whereIn('status_pembayaran', Pembayaran::QRIS_PAID)->exists()
                || ! in_array($payment->status_pembayaran, Pembayaran::QRIS_TERMINAL, true)
                || Pembayaran::where('id_transaksi', $trx->id_transaksi)->where('metode_pembayaran', 'qris')
                    ->whereIn('status_pembayaran', Pembayaran::QRIS_IN_PROGRESS)->exists()) {
                throw new RuntimeException('Pembayaran tidak dapat di-reset. Gunakan Cek Status QRIS untuk pembayaran yang masih diproses.');
            }

            return $payment; // Preserve status, token, order, timestamps and all accounting.
        });
    }

    public function handleMidtransSettlement(Pembayaran $pembayaran, array $payload): Pembayaran
    {
        $result = DB::transaction(function () use ($pembayaran, $payload) {
            $transactionId = Pembayaran::whereKey($pembayaran->id_pembayaran)->value('id_transaksi');
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($transactionId);
            $payment = Pembayaran::whereKey($pembayaran->id_pembayaran)->lockForUpdate()->firstOrFail();
            $payment->setRelation('transaksiPenjualan', $trx);
            $this->assertRacikanPaymentReady($trx);
            // CURRENT reads are essential after waiting on the parent lock:
            // a webhook may have established an older repeatable-read snapshot.
            $hasJournal = \App\Models\JurnalEntry::where('ref_type', 'payment')
                ->where('ref_id', $payment->id_pembayaran)->lockForUpdate()->first() !== null;
            if ($payment->status_pembayaran === 'settled_to_bank'
                || $payment->status_pembayaran === 'paid_by_customer') {
                // Completed payments retain their saved MDR even if current settings change.
                if (! $hasJournal) {
                    app(PaymentJournalService::class)->postQrisSettlement($payment);
                }
                $this->ensurePharmacyQueueIfEligible($trx);

                return $payment->refresh();
            }
            if ($payment->metode_pembayaran !== 'qris'
                || Pembayaran::where('id_transaksi', $trx->id_transaksi)->whereKeyNot($payment->id_pembayaran)
                    ->whereIn('status_pembayaran', Pembayaran::QRIS_PAID)->lockForUpdate()->first() !== null) {
                Log::warning('midtrans.payment_conflict', [
                    'transaction_id' => $trx->id_transaksi, 'payment_id' => $payment->id_pembayaran,
                    'order_id' => $payment->order_id, 'reason' => 'another_payment_succeeded_or_method_changed',
                ]);
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Transaksi sudah memiliki pembayaran berhasil atau metode pembayaran berubah.');
            }
            return $this->handleMidtransSettlementInTransaction($payment, $payload);
        });
        // Keep the existing caller-visible model contract, using only authoritative saved values.
        $pembayaran->setRawAttributes($result->getAttributes(), true);
        $pembayaran->setRelations($result->getRelations());
        return $pembayaran;
    }

    private function handleMidtransSettlementInTransaction(Pembayaran $pembayaran, array $payload): Pembayaran
    {
        $gross = $this->parseAmount($payload['gross_amount'] ?? $pembayaran->gross_amount);
        if ($gross <= 0) {
            throw new RuntimeException('Gross amount tidak valid untuk settlement.');
        }

        $mdrAmount = $this->computeMdr($gross);
        $netAmount = $gross - $mdrAmount;
        $settledAt = $this->parseSettlementTime($payload['settlement_time'] ?? null);

        $this->setPembayaranField($pembayaran, 'metode_pembayaran', 'qris');
        $this->setPembayaranField($pembayaran, 'gross_amount', $gross);
        $this->setPembayaranField($pembayaran, 'fee_mdr', $mdrAmount);
        $this->setPembayaranField($pembayaran, 'mdr_amount', $mdrAmount);
        $this->setPembayaranField($pembayaran, 'net_amount', $netAmount);
        $this->setPembayaranField($pembayaran, 'status_pembayaran', 'paid_by_customer');

        if (Schema::hasColumn('pembayarans', 'tgl_pembayaran')) {
            $pembayaran->tgl_pembayaran = $settledAt;
        }
        if (Schema::hasColumn('pembayarans', 'settled_at')) {
            $pembayaran->settled_at = $settledAt;
        }

        $transactionId = $payload['transaction_id'] ?? null;
        if ($transactionId) {
            if (Schema::hasColumn('pembayarans', 'gateway_transaction_id')) {
                $pembayaran->gateway_transaction_id = $transactionId;
            }
            if (Schema::hasColumn('pembayarans', 'midtrans_transaction_id')) {
                $pembayaran->midtrans_transaction_id = $transactionId;
            }
        }

        $pembayaran->save();

        $trx = $pembayaran->transaksiPenjualan;
        if ($trx) {
            $trx->status_pembayaran = 'paid';
            $trx->save();

            app(InvoiceNumberService::class)->ensureInvoiceNumber($trx);
        }

        app(PaymentJournalService::class)->postQrisSettlement($pembayaran);

        if ($trx) {
            $this->ensurePharmacyQueueIfEligible($trx->refresh());
        }

        return $pembayaran->refresh();
    }

    /**
     * Reconcile a successful payment with the pharmacy queue without making
     * ineligible service-only payments fail. Unexpected queue/database errors
     * still propagate and roll back the caller's payment transaction.
     */
    public function assertRacikanPaymentReady(TransaksiPenjualan $trx): void
    {
        app(TransactionIdentityService::class)->assertFinalizable($trx);
        if ($trx->finalized_at === null && $trx->detailTransaksis()->whereNotNull('racikan_component_type')->exists()) {
            throw new RuntimeException('Transaksi racikan harus difinalisasi sebelum pembayaran berhasil.');
        }
    }

    public function ensurePharmacyQueueIfEligible(TransaksiPenjualan $trx): void
    {
        $queueService = app(PharmacyPickupQueueService::class);
        if ($queueService->qualifies($trx)) {
            $queueService->ensureForPaidTransaction($trx);
        }
    }

    public function syncQrisStatus(string $idTransaksi): Pembayaran
    {
        return DB::transaction(function () use ($idTransaksi) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($idTransaksi);
            app(ClinicalSaleClaimService::class)->assertOwner($trx);
            $pembayaran = Pembayaran::where('id_transaksi', $trx->id_transaksi)
                ->latestAttempt()->lockForUpdate()->firstOrFail();

            if ($pembayaran->metode_pembayaran !== 'qris') {
                throw new RuntimeException('Status sinkronisasi hanya tersedia untuk pembayaran QRIS.');
            }

            $pembayaran->setRelation('transaksiPenjualan', $trx);
            if (in_array($pembayaran->status_pembayaran, ['paid_by_customer', 'settled_to_bank'], true)
                && $trx?->status_pembayaran === 'paid') {
                if ($trx) {
                    $this->ensurePharmacyQueueIfEligible($trx->refresh());
                }
                return $pembayaran;
            }

            if (! in_array($pembayaran->status_pembayaran, array_merge(Pembayaran::QRIS_IN_PROGRESS, Pembayaran::QRIS_TERMINAL), true)) {
                throw new RuntimeException('Pembayaran QRIS tidak sedang menunggu status.');
            }

            if (! $trx || $trx->status_pembayaran !== 'unpaid') {
                throw new RuntimeException('Transaksi QRIS sudah selesai atau tidak ditemukan.');
            }

            $payload = $this->validatedQrisStatus($pembayaran, $trx);

            $synced = app(MidtransWebhookService::class)->handle($payload);
            if (! $synced) {
                throw new RuntimeException('Status pembayaran Midtrans tidak dapat diproses.');
            }

            return $synced->refresh();
        });
    }

    /** Read-only gateway lookup shared by recovery and terminal retry verification. */
    private function validatedQrisStatus(Pembayaran $payment, TransaksiPenjualan $trx): array
    {
        $orderId = trim((string) $payment->order_id);
        if ($orderId === '') {
            throw new RuntimeException('Order ID Midtrans tidak tersedia. Periksa pembayaran sebelum membuat QRIS baru.');
        }
        $remote = app(MidtransHttpClient::class)->getTransactionStatus($orderId);
        if (trim((string) ($remote['order_id'] ?? '')) !== $orderId) {
            throw new RuntimeException('Order ID Midtrans tidak cocok dengan pembayaran lokal.');
        }
        $gross = $this->parseAmount($remote['gross_amount'] ?? null);
        if ($gross <= 0 || $gross !== (int) ($payment->gross_amount ?: $trx->total)) {
            throw new RuntimeException('Nominal transaksi Midtrans tidak cocok dengan pembayaran lokal.');
        }
        $status = strtolower(trim((string) ($remote['transaction_status'] ?? '')));
        if (! in_array($status, ['settlement', 'capture', 'pending', 'expire', 'cancel', 'deny', 'failure'], true)) {
            throw new RuntimeException('Status transaksi Midtrans belum didukung untuk sinkronisasi.');
        }

        return array_replace($remote, ['order_id' => $orderId, 'gross_amount' => (string) $gross, 'transaction_status' => $status]);
    }

    private function resolveTotalTagihan(TransaksiPenjualan $trx): int
    {
        $totals = $this->calculateTotals($trx);

        return $totals['total'];
    }

    private function generateOrderId(TransaksiPenjualan $trx): string
    {
        $base = $trx->no_transaksi ?: $trx->id_transaksi;

        return $base.'-'.now()->format('YmdHis').'-'.Str::upper(Str::random(6));
    }

    private function buildSnapPayload(TransaksiPenjualan $trx, string $orderId, int $grossAmount): array
    {
        $pasien = $trx->pasien;

        $totals = $this->calculateTotals($trx);
        $discountPercent = $totals['discount_percent'];
        $discountAmount = $totals['diskon'];

        $items = $trx->detailTransaksis->map(function ($detail) {
            $name = $detail->nama_item_snapshot ?? $detail->id_item ?? 'Item';
            $name = preg_replace('/\s+/', ' ', trim((string) $name)) ?: 'Item';
            if (str_starts_with($name, 'Layanan')) {
                $name = 'Layanan Medis';
            }
            if (mb_strlen($name) > 50) {
                $name = mb_substr($name, 0, 50);
            }

            return [
                'id' => $detail->id_item ?? $detail->id_detail,
                'price' => (int) $detail->harga_satuan,
                'quantity' => (int) $detail->qty,
                'name' => $name,
            ];
        })->values()->all();

        if ($discountAmount > 0) {
            $items[] = [
                'id' => 'DISKON',
                'price' => -$discountAmount,
                'quantity' => 1,
                'name' => sprintf('Diskon (%.2f%%)', $discountPercent),
            ];
        }
        $itemsTotal = collect($items)->sum(fn ($item) => (int) $item['price'] * (int) $item['quantity']);
        if ($itemsTotal !== $grossAmount && $items !== []) {
            $delta = $grossAmount - $itemsTotal;
            $items[] = [
                'id' => 'PENYESUAIAN',
                'price' => $delta,
                'quantity' => 1,
                'name' => 'Penyesuaian',
            ];
            $itemsTotal = collect($items)->sum(fn ($item) => (int) $item['price'] * (int) $item['quantity']);
        }

        Log::info('midtrans.snap_payload_totals', [
            'id_transaksi' => $trx->id_transaksi,
            'order_id' => $orderId,
            'gross_amount' => $grossAmount,
            'items_total' => $itemsTotal,
            'diskon' => $discountAmount,
        ]);

        $customerDetails = [
            'first_name' => $pasien?->no_rm ?? $pasien?->id_pasien ?? 'Customer',
        ];

        if (! empty($pasien?->no_telp)) {
            $customerDetails['phone'] = $pasien->no_telp;
        }
        if (! empty($pasien?->alamat)) {
            $customerDetails['address'] = $pasien->alamat;
        }

        return [
            'transaction_details' => [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
            ],
            'customer_details' => $customerDetails,
            'item_details' => $items,
            'enabled_payments' => ['gopay', 'shopeepay'],
        ];
    }

    private function setPembayaranField(Pembayaran $pembayaran, string $field, $value): void
    {
        if (Schema::hasColumn('pembayarans', $field)) {
            $pembayaran->{$field} = $value;
        }
    }

    public function calculateTotals(TransaksiPenjualan $trx): array
    {
        return app(TransactionTotalService::class)->calculate($trx);
    }

    private function ensureFinalized(TransaksiPenjualan $trx): void
    {
        app(TransactionIdentityService::class)->assertFinalizable($trx);
        if ($trx->finalized_at !== null) {
            return;
        }

        // Finalization is a lifecycle operation. Accounting posting is deferred to
        // the confirmed-payment phase and is intentionally not performed here.
        app(TransaksiPostingService::class)->finalize($trx);
    }

    private function generatePembayaranId(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $id = 'PB'.now()->format('ymdHis').Str::upper(Str::random(6));
            if (! Pembayaran::whereKey($id)->exists()) {
                return $id;
            }
        }

        throw new RuntimeException('Gagal membuat id pembayaran unik.');
    }

    private function computeMdr(int $grossAmount): int
    {
        // grossAmount is the final payable amount after discount, not the subtotal.
        $threshold = (int) Setting::get('qris_mdr_free_threshold', 100000);
        if ($grossAmount <= $threshold) {
            return 0;
        }

        // The database setting is the single authoritative MDR source.
        $rate = (float) Setting::get('qris_mdr_percent', 0.007);
        if ($rate < 0) {
            $rate = 0;
        }

        // Charge the whole amount above the threshold; retain existing Rupiah half-up rounding.
        return (int) round($grossAmount * $rate);
    }

    private function parseAmount($value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_numeric($value)) {
            return (int) round((float) $value);
        }

        return (int) preg_replace('/[^0-9\\-]/', '', (string) $value);
    }

    private function parseSettlementTime($value): Carbon
    {
        if (! $value) {
            return now();
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return now();
        }
    }
}
