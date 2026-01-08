<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\Schema;

class InvoiceController extends Controller
{
    public function show(string $id_transaksi)
    {
        $trx = TransaksiPenjualan::with([
            'pasien',
            'dokter.user',
            'kasir.user',
            'detailTransaksis',
            'pembayarans' => fn ($query) => $query->latest('created_at'),
        ])->findOrFail($id_transaksi);

        $latestPayment = $trx->pembayarans->first();

        $detailSubtotal = $trx->detailTransaksis->sum('subtotal');
        $ppn = $trx->detailTransaksis->sum(function ($detail) {
            return (int) ($detail->ppn_amount ?? 0);
        });

        $subtotal = $detailSubtotal;
        if (Schema::hasColumn('transaksi_penjualans', 'subtotal') && $trx->subtotal !== null) {
            $subtotal = (int) $trx->subtotal;
        }

        $diskon = 0;
        if (Schema::hasColumn('transaksi_penjualans', 'diskon') && $trx->diskon !== null) {
            $diskon = (int) $trx->diskon;
        }

        $total = $subtotal - $diskon + $ppn;
        if (Schema::hasColumn('transaksi_penjualans', 'total') && $trx->total !== null) {
            $total = (int) $trx->total;
        }

        return view('kasir.invoice', [
            'trx' => $trx,
            'latestPayment' => $latestPayment,
            'subtotal' => $subtotal,
            'diskon' => $diskon,
            'ppn' => $ppn,
            'total' => $total,
        ]);
    }
}
