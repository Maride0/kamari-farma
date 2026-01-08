<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pembayaran;
use App\Services\SettlementService;
use Illuminate\Http\JsonResponse;

class PembayaranSettlementController extends Controller
{
    public function markSettled(string $id, SettlementService $service): JsonResponse
    {
        $pembayaran = Pembayaran::findOrFail($id);
        $pembayaran = $service->markSettled($pembayaran);

        return response()->json([
            'success' => true,
            'pembayaran' => $pembayaran,
        ]);
    }
}
