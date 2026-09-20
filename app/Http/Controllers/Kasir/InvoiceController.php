<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Services\IndonesianNumberToWords;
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
            'total' => $totals['total'],
            'terbilang' => IndonesianNumberToWords::rupiah((int) $totals['total']),
            'apotekName' => (string) Setting::get('apotek_name', 'Apotek Kamari Farma'),
            'apotekSia' => (string) Setting::get('apotek_sia', ''),
            'apotekAddress' => (string) Setting::get('apotek_address', ''),
            'apotekPhone' => (string) Setting::get('apotek_phone', ''),
            'apotekerName' => (string) Setting::get('apoteker_penanggung_jawab_name', ''),
            'apotekerSipa' => (string) Setting::get('apoteker_sipa', ''),
        ]);
    }
}
