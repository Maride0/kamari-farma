<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use App\View\CashierError;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class TransaksiQrisController extends Controller
{
    public function payQris(string $id_transaksi, PaymentService $service): JsonResponse
    {
        try {
            $pembayaran = $service->payQris($id_transaksi);
        } catch (ModelNotFoundException $exception) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => CashierError::message($exception),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'order_id' => $pembayaran->order_id,
            'snap_token' => $pembayaran->snap_token,
            'pembayaran' => $pembayaran,
            'transaksi_status' => $pembayaran->transaksiPenjualan?->status_pembayaran,
        ]);
    }
}
