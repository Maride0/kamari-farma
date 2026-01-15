<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use App\Services\PaymentService;

class InvoiceController extends Controller
{
    public function show(string $id_transaksi)
    {
        $trx = TransaksiPenjualan::with([
            'pasien',
            'dokter.user',
            'kasir.user',
            'detailTransaksis.item',
            'pembayarans' => fn ($query) => $query->latest('created_at'),
        ])->findOrFail($id_transaksi);

        $latestPayment = $trx->pembayarans->first();

        $totals = app(PaymentService::class)->calculateTotals($trx);

        return view('kasir.invoice', [
            'trx' => $trx,
            'latestPayment' => $latestPayment,
            'subtotal' => $totals['subtotal'],
            'diskon' => $totals['diskon'],
            'ppn' => $totals['ppn'],
            'total' => $totals['total'],
        ]);
    }
}
