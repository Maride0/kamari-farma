<?php

namespace App\Services;

use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class MidtransWebhookService
{
    public function handle(array $payload): ?Pembayaran
    {
        $orderId = (string) ($payload['order_id'] ?? '');
        $status = strtolower((string) ($payload['transaction_status'] ?? ''));
        $fraudStatus = strtolower((string) ($payload['fraud_status'] ?? ''));
        $paymentType = (string) ($payload['payment_type'] ?? '');
        $grossAmount = $this->parseAmount($payload['gross_amount'] ?? null);
        $transactionId = $payload['transaction_id'] ?? null;

        return DB::transaction(function () use ($payload, $orderId, $status, $fraudStatus, $paymentType, $grossAmount, $transactionId) {
            if ($orderId === '') {
                Log::warning('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => null,
                    'action' => 'invalid_payload',
                    'reason' => 'missing_order_id',
                ]);
                return null;
            }

            // Keep the payment lock order aligned with cash/recovery paths:
            // transaction first, then payment. This avoids a transaction/payment
            // inversion when queue reconciliation subsequently locks the transaction.
            $paymentKey = Pembayaran::where('order_id', $orderId)->value('id_pembayaran');
            $unlockedPayment = $paymentKey ? Pembayaran::find($paymentKey) : null;
            $transaction = $unlockedPayment?->transaksiPenjualan
                ? TransaksiPenjualan::whereKey($unlockedPayment->id_transaksi)->lockForUpdate()->first()
                : null;
            $pembayaran = $paymentKey ? Pembayaran::whereKey($paymentKey)->lockForUpdate()->first() : null;
            if (! $pembayaran) {
                Log::warning('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => null,
                    'action' => 'pembayaran_not_found',
                    'reason' => 'order_id_not_found',
                ]);
                return null;
            }

            if ($pembayaran->order_id !== $orderId || $pembayaran->metode_pembayaran !== 'qris') {
                return null; // The authoritative attempt changed while waiting for the transaction lock.
            }
            $pembayaran->setRelation('transaksiPenjualan', $transaction);
            if ($transaction) app(PaymentService::class)->assertRacikanPaymentReady($transaction);

            $hasJournal = JurnalEntry::where('ref_type', 'payment')
                ->where('ref_id', $pembayaran->id_pembayaran)
                ->lockForUpdate()->first() !== null;
            if ($hasJournal) {
                if ($pembayaran->transaksiPenjualan) {
                    app(PaymentService::class)->ensurePharmacyQueueIfEligible($pembayaran->transaksiPenjualan);
                }
                Log::info('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => $pembayaran->id_pembayaran,
                    'action' => 'skipped_journal_exists',
                    'reason' => 'payment_journal_exists',
                ]);
                return $pembayaran;
            }
            $alreadySettled = in_array($pembayaran->status_pembayaran, ['paid_by_customer', 'settled_to_bank'], true);
            $isCaptureSuccess = $status === 'capture' && $fraudStatus !== 'challenge';
            $isSettlementSuccess = $status === 'settlement';
            if (in_array(Pembayaran::normalizeQrisStatus($pembayaran->status_pembayaran), Pembayaran::QRIS_TERMINAL, true)
                && ! $isSettlementSuccess && ! $isCaptureSuccess) {
                Log::info('midtrans.webhook', [
                    'order_id' => $orderId, 'payment_id' => $pembayaran->id_pembayaran,
                    'transaction_status' => $status, 'action' => 'ignored_terminal_regression',
                ]);
                return $pembayaran; // No metadata/status/timestamp changes on retired orders.
            }
            if ($alreadySettled && ! $hasJournal && ($isSettlementSuccess || $isCaptureSuccess)) {
                app(PaymentJournalService::class)->postQrisSettlement($pembayaran);
                if ($pembayaran->transaksiPenjualan) {
                    app(PaymentService::class)->ensurePharmacyQueueIfEligible($pembayaran->transaksiPenjualan);
                }
                Log::info('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => $pembayaran->id_pembayaran,
                    'action' => 'repost_missing_journal',
                    'reason' => 'already_settled_missing_journal',
                ]);
                return $pembayaran;
            }
            if ($alreadySettled && ! in_array($status, ['settlement', 'capture'], true)) {
                if ($pembayaran->transaksiPenjualan) {
                    app(PaymentService::class)->ensurePharmacyQueueIfEligible($pembayaran->transaksiPenjualan);
                }
                Log::warning('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => $pembayaran->id_pembayaran,
                    'action' => 'ignored_for_settled',
                    'reason' => 'already_settled',
                ]);
                return $pembayaran;
            }

            $this->setPembayaranField($pembayaran, 'metode_pembayaran', 'qris');

            if ($isSettlementSuccess || $isCaptureSuccess) {
                Log::info('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => $pembayaran->id_pembayaran,
                    'action' => 'posted_settlement',
                    'reason' => $status,
                ]);

                return app(PaymentService::class)->handleMidtransSettlement($pembayaran, $payload);
            }

            if ($status === 'capture' && $fraudStatus === 'challenge') {
                $this->setPembayaranField($pembayaran, 'status_pembayaran', 'unpaid');
                $pembayaran->save();
                Log::info('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => $pembayaran->id_pembayaran,
                    'action' => 'status_updated',
                    'reason' => 'capture_challenge_unpaid',
                ]);

                return $pembayaran->refresh();
            }

            if ($grossAmount > 0) {
                $this->setPembayaranField($pembayaran, 'gross_amount', $grossAmount);
            }
            if ($transactionId) {
                if (Schema::hasColumn('pembayarans', 'gateway_transaction_id')) {
                    $pembayaran->gateway_transaction_id = $transactionId;
                }
                if (Schema::hasColumn('pembayarans', 'midtrans_transaction_id')) {
                    $pembayaran->midtrans_transaction_id = $transactionId;
                }
            }

            $mappedStatus = $this->mapStatus($status);
            if ($mappedStatus) {
                $this->setPembayaranField($pembayaran, 'status_pembayaran', $mappedStatus);
                $action = in_array($status, ['refund', 'partial_refund'], true)
                    ? 'refund_received'
                    : 'status_updated';
                Log::info('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => $pembayaran->id_pembayaran,
                    'action' => $action,
                    'reason' => $status,
                ]);
            } else {
                Log::warning('midtrans.webhook', [
                    'order_id' => $orderId,
                    'transaction_status' => $status,
                    'fraud_status' => $fraudStatus,
                    'payment_type' => $paymentType,
                    'payment_id' => $pembayaran->id_pembayaran,
                    'action' => 'status_unmapped',
                    'reason' => 'unmapped_status',
                ]);
            }

            $pembayaran->save();

            return $pembayaran->refresh();
        });
    }

    private function mapStatus(?string $status): ?string
    {
        return match ($status) {
            'pending' => 'unpaid',
            'expire' => 'expired',
            'cancel', 'deny', 'failure' => 'failed',
            'partial_refund', 'refund' => 'failed',
            default => null,
        };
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

    private function setPembayaranField(Pembayaran $pembayaran, string $field, $value): void
    {
        if (Schema::hasColumn('pembayarans', $field)) {
            $pembayaran->{$field} = $value;
        }
    }
}
