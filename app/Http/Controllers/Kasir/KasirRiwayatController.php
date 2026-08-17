<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class KasirRiwayatController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $this->buildFilters($request);
        $settledStatuses = ['settlement', 'paid', 'capture', 'paid_by_customer', 'settled_to_bank', 'settled'];
        $inProgressStatuses = ['pending', 'created', 'authorize', 'unpaid'];
        $failedStatuses = ['expire', 'expired', 'cancel', 'deny', 'failure', 'failed'];
        $deleteAllowedStatuses = ['draft', ...$inProgressStatuses, ...$failedStatuses];

        $query = TransaksiPenjualan::query()
            ->with([
                'pasien',
                'dokter.user',
                'rme.dokter.user',
                'kasir.user',
                'pembayarans' => function ($query) {
                    $query->latest('created_at');
                },
            ]);

        if ($filters['from']) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }

        if ($filters['to']) {
            $query->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }

        if ($filters['method']) {
            $query->whereHas('pembayarans', function ($query) use ($filters) {
                $query->where('metode_pembayaran', $filters['method']);
            });
        }

        if ($filters['q']) {
            $search = $filters['q'];
            $query->where(function ($query) use ($search) {
                $query->where('no_transaksi', 'like', "%{$search}%")
                    ->orWhere('id_transaksi', 'like', "%{$search}%")
                    ->orWhereHas('pasien', function ($query) use ($search) {
                        $query->where('nama_pasien', 'like', "%{$search}%")
                            ->orWhere('no_rm', 'like', "%{$search}%")
                            ->orWhere('no_telp', 'like', "%{$search}%");
                    })
                    ->orWhereHas('pembayarans', function ($query) use ($search) {
                        $query->where('order_id', 'like', "%{$search}%")
                            ->orWhere('gateway_transaction_id', 'like', "%{$search}%");
                    });
            });
        }

        if ($filters['sort'] === 'oldest') {
            $query->orderBy('tgl_transaksi')
                ->orderBy('created_at');
        } else {
            $query->orderByDesc('tgl_transaksi')
                ->orderByDesc('created_at');
        }

        $transactions = $query->paginate(25)->withQueryString();

        return view('kasir.riwayat', [
            'transactions' => $transactions,
            'filters' => $filters,
            'settledStatuses' => $settledStatuses,
            'inProgressStatuses' => $inProgressStatuses,
            'failedStatuses' => $failedStatuses,
            'deleteAllowedStatuses' => $deleteAllowedStatuses,
        ]);
    }

    public function show(string $id_transaksi): View
    {
        $settledStatuses = ['settlement', 'paid', 'capture', 'paid_by_customer', 'settled_to_bank', 'settled'];
        $inProgressStatuses = ['pending', 'created', 'authorize', 'unpaid'];
        $failedStatuses = ['expire', 'expired', 'cancel', 'deny', 'failure', 'failed'];

        $trx = TransaksiPenjualan::with([
            'pasien',
            'dokter.user',
            'rme.dokter.user',
            'detailTransaksis.item',
            'pembayarans' => function ($query) {
                $query->latest('created_at');
            },
        ])->whereKey($id_transaksi)->firstOrFail();

        $latestPayment = $trx->pembayarans->first();
        $subtotal = (int) $trx->detailTransaksis->sum('subtotal');
        $discountPercent = (float) ($trx->diskon ?? 0);
        $discountAmount = (int) round($subtotal * ($discountPercent / 100));

        $totals = app(PaymentService::class)->calculateTotals($trx);
        $ppn = (int) ($totals['ppn'] ?? 0);
        $computedTotal = (int) ($totals['total'] ?? max($subtotal - $discountAmount, 0));
        $totalTagihan = $trx->total !== null ? (int) $trx->total : $computedTotal;

        return view('kasir.riwayat_detail', [
            'trx' => $trx,
            'latestPayment' => $latestPayment,
            'subtotal' => $subtotal,
            'discountPercent' => $discountPercent,
            'discountAmount' => $discountAmount,
            'ppn' => $ppn,
            'totalTagihan' => $totalTagihan,
            'settledStatuses' => $settledStatuses,
            'inProgressStatuses' => $inProgressStatuses,
            'failedStatuses' => $failedStatuses,
        ]);
    }

    public function bulkDelete(Request $request)
    {
        $payload = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['string', 'exists:transaksi_penjualans,id_transaksi'],
        ]);

        $settledStatuses = ['settlement', 'paid', 'capture', 'paid_by_customer', 'settled_to_bank', 'settled'];
        $inProgressStatuses = ['pending', 'created', 'authorize', 'unpaid'];
        $failedStatuses = ['expire', 'expired', 'cancel', 'deny', 'failure', 'failed'];
        $deleteAllowedStatuses = ['draft', ...$inProgressStatuses, ...$failedStatuses];

        $transactions = TransaksiPenjualan::with([
            'pembayarans' => function ($query) {
                $query->latest('created_at');
            },
        ])->whereIn('id_transaksi', $payload['ids'])->get();

        $forbidden = [];

        foreach ($transactions as $trx) {
            $latestPayment = $trx->pembayarans->first();
            $status = $latestPayment?->status_pembayaran ?? 'draft';

            if ($trx->status_pembayaran !== 'unpaid' || in_array($status, $settledStatuses, true)) {
                $forbidden[] = $trx->id_transaksi;
                continue;
            }

            if (! in_array($status, $deleteAllowedStatuses, true)) {
                $forbidden[] = $trx->id_transaksi;
            }
        }

        if ($forbidden !== []) {
            return response()->json([
                'message' => 'Terdapat transaksi LUNAS atau status tidak diizinkan untuk dihapus.',
                'ids' => $forbidden,
            ], 422);
        }

        \DB::transaction(function () use ($transactions) {
            $transactions->each->delete();
        });

        return response()->json(['success' => true]);
    }

    private function buildFilters(Request $request): array
    {
        $from = $this->parseDate($request->query('from'));
        $to = $this->parseDate($request->query('to'));

        $method = $request->query('method');
        if (! in_array($method, ['qris', 'cash'], true)) {
            $method = null;
        }

        $sort = $request->query('sort') === 'oldest' ? 'oldest' : 'newest';

        return [
            'q' => trim((string) $request->query('q', '')) ?: null,
            'from' => $from,
            'to' => $to,
            'method' => $method,
            'sort' => $sort,
        ];
    }

    private function parseDate(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $exception) {
            return null;
        }
    }
}
