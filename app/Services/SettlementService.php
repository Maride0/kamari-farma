<?php

namespace App\Services;

use App\Models\Pembayaran;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

            // Idempotent: already settled
            if (($pembayaran->status_pembayaran ?? null) === 'settled_to_bank') {
                return $pembayaran->refresh();
            }

            // Only allow settlement after customer paid
            if (($pembayaran->status_pembayaran ?? null) !== 'paid_by_customer') {
                throw new RuntimeException('Pembayaran belum paid_by_customer, tidak bisa settlement ke bank.');
            }

            // Ensure fee_mdr default
            if (Schema::hasColumn('pembayarans', 'fee_mdr') && $pembayaran->fee_mdr === null) {
                $pembayaran->fee_mdr = 0;
            }

            // Compute net_amount if column exists
            if (Schema::hasColumn('pembayarans', 'net_amount')) {
                $gross = (int) ($pembayaran->gross_amount ?? 0);
                $fee = (int) ($pembayaran->fee_mdr ?? 0);
                $pembayaran->net_amount = $gross - $fee;
            }

            // Mark settled
            $this->setPembayaranField($pembayaran, 'status_pembayaran', 'settled_to_bank');

            $pembayaran->save();

            // Post settlement journal (should also be idempotent by ref_type/ref_id)
            app(GenerateJurnalService::class)->postSettlement($pembayaran);

            return $pembayaran->refresh();
        });
    }

    private function setPembayaranField(Pembayaran $pembayaran, string $field, $value): void
    {
        if (Schema::hasColumn('pembayarans', $field)) {
            $pembayaran->{$field} = $value;
        }
    }
}
