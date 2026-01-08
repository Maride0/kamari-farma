<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;

class TransaksiPaymentController extends Controller
{
    public function payCash(string $id_transaksi, PaymentService $service): JsonResponse
    {
        $pembayaran = $service->payCash($id_transaksi);

        return response()->json([
            'success' => true,
            'transaksi_status' => $pembayaran->transaksiPenjualan?->status_pembayaran,
            'pembayaran' => $pembayaran,
        ]);
    }
}
