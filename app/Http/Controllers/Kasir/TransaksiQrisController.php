<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;

class TransaksiQrisController extends Controller
{
    public function payQris(string $id_transaksi, PaymentService $service): JsonResponse
    {
        $pembayaran = $service->payQris($id_transaksi);

        return response()->json([
            'success' => true,
            'order_id' => $pembayaran->order_id,
            'snap_token' => $pembayaran->snap_token,
            'pembayaran' => $pembayaran,
            'transaksi_status' => $pembayaran->transaksiPenjualan?->status_pembayaran,
        ]);
    }
}
