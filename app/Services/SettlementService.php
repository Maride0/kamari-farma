<?php

namespace App\Services;

use App\Models\Pembayaran;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SettlementService
{
    public function markSettled(Pembayaran $pembayaran): Pembayaran
    {
        return DB::transaction(function () use ($pembayaran) {
            // Lock row (avoid double click / parallel requests)
            $pembayaran = Pembayaran::whereKey($pembayaran->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $payoutAt = now();

            // Idempotent: already settled
            if (($pembayaran->status_pembayaran ?? null) === 'settled_to_bank') {
                return $pembayaran->refresh();
            }

            // Only allow settlement after customer paid
            if (($pembayaran->status_pembayaran ?? null) !== 'paid_by_customer') {
                throw new RuntimeException('Pembayaran belum paid_by_customer, tidak bisa settlement ke bank.');
            }

            // The payout journal validates the stored net amount and creates
            // only the Bank <-> QRIS clearing asset transfer. Status changes
            // only after that operation succeeds in this transaction.
            app(PaymentJournalService::class)->postQrisPayout($pembayaran, $payoutAt);

            $pembayaran->status_pembayaran = 'settled_to_bank';
            $pembayaran->save();

            return $pembayaran->refresh();
        });
    }
}
