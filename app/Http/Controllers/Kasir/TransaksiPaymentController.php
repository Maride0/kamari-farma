<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use App\View\CashierError;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TransaksiPaymentController extends Controller
{
    public function payCash(Request $request, string $id_transaksi, PaymentService $service): JsonResponse
    {
        $payload = $request->validate([
            'cash_amount' => ['required', 'integer', 'regex:/^[0-9]+$/', 'min:0', 'max:'.PHP_INT_MAX],
        ], [
            'cash_amount.required' => 'Jumlah uang yang dibayar wajib diisi.',
            'cash_amount.integer' => 'Jumlah uang yang dibayar harus berupa bilangan bulat Rupiah.',
            'cash_amount.regex' => 'Jumlah uang yang dibayar harus berupa angka tanpa pemisah.',
        ]);
        $cashAmount = (int) $payload['cash_amount'];
        try {
            $pembayaran = $service->payCash($id_transaksi, $cashAmount);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => CashierError::message($exception)],
                $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 422);
        }

        return response()->json([
            'success' => true,
            'cash_amount' => $cashAmount,
            'total' => $pembayaran->gross_amount,
            'change' => $cashAmount - $pembayaran->gross_amount,
            'transaksi_status' => $pembayaran->transaksiPenjualan?->status_pembayaran,
            'pembayaran' => $pembayaran,
        ]);
    }
}
