<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pembayaran;
use App\Services\SettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PembayaranSettlementController extends Controller
{
    public function markSettled(Request $request, string $id, SettlementService $service): JsonResponse|\Illuminate\Http\RedirectResponse
    {
        $pembayaran = Pembayaran::findOrFail($id);

        try {
            $pembayaran = $service->markSettled($pembayaran);
        } catch (RuntimeException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                ], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if (! $request->expectsJson()) {
            return back()->with('success', 'Dana QRIS berhasil ditandai sudah masuk bank.');
        }

        return response()->json([
            'success' => true,
            'pembayaran' => $pembayaran,
        ]);
    }
}
