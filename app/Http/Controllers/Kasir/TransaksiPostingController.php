<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use App\Services\TransaksiPostingService;
use Illuminate\Http\JsonResponse;

class TransaksiPostingController extends Controller
{
    public function finalize(string $id_transaksi, TransaksiPostingService $service): JsonResponse
    {
        $trx = TransaksiPenjualan::findOrFail($id_transaksi);
        $trx = $service->finalize($trx);

        return response()->json([
            'success' => true,
            'status_pembayaran' => $trx->status_pembayaran,
            'transaksi' => $trx,
        ]);
    }
}
