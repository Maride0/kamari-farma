<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use App\Services\TransaksiPostingService;
use App\View\CashierError;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class TransaksiPostingController extends Controller
{
    public function finalize(string $id_transaksi, TransaksiPostingService $service): JsonResponse
    {
        $trx = TransaksiPenjualan::findOrFail($id_transaksi);
        try {
            $trx = $service->finalize($trx);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => CashierError::message($exception)], 422);
        }

        return response()->json([
            'success' => true,
            'status_pembayaran' => $trx->status_pembayaran,
            'transaksi' => $trx,
        ]);
    }
}
