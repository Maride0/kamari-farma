<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class KasirQrisTestController extends Controller
{
    public function index(): View
    {
        return view('kasir.qris-test');
    }

    public function pay(Request $request, PaymentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'id_transaksi' => ['required', 'string'],
        ]);

        $pembayaran = $service->payQris($validated['id_transaksi']);

        return back()->with([
            'status' => 'QRIS request created.',
            'order_id' => $pembayaran->order_id,
            'snap_token' => $pembayaran->snap_token,
            'id_pembayaran' => $pembayaran->id_pembayaran,
        ]);
    }
}
