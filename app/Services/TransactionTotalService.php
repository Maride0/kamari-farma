<?php

namespace App\Services;

use App\Models\TransaksiPenjualan;

/**
 * Provides the authoritative current operational total for a transaction.
 *
 * Kamari Farma is non-PKP for the current scope, so this calculation excludes
 * sales PPN. The discount remains a percentage stored on the transaction.
 */
class TransactionTotalService
{
    public function calculate(TransaksiPenjualan $trx): array
    {
        $details = $trx->relationLoaded('detailTransaksis')
            ? $trx->detailTransaksis
            : $trx->detailTransaksis()->get();

        $subtotal = (int) $details->sum(function ($detail): int {
            if ($detail->subtotal !== null) {
                return (int) $detail->subtotal;
            }

            return (int) $detail->qty * (int) $detail->harga_satuan;
        });

        $discountPercent = (float) ($trx->diskon ?? 0);
        $discountAmount = (int) round($subtotal * ($discountPercent / 100));
        $total = max($subtotal - $discountAmount, 0);

        return [
            'subtotal' => $subtotal,
            'discount_percent' => $discountPercent,
            'diskon' => $discountAmount,
            'dpp' => $total,
            'ppn' => 0,
            'total' => $total,
        ];
    }
}
