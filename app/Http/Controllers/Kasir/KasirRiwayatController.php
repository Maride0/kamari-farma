<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use App\Models\JurnalEntry;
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
        $postedIds = JurnalEntry::where('ref_type', 'revenue')
            ->whereIn('ref_id', $transactions->getCollection()->pluck('id_transaksi'))
            ->pluck('ref_id')
            ->flip();
        $transactions->getCollection()->each(function ($trx) use ($postedIds) {
            $trx->is_revenue_posted = $postedIds->has($trx->id_transaksi);
        });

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
        $computedTotal = (int) ($totals['total'] ?? max($subtotal - $discountAmount, 0));
        $totalTagihan = $trx->total !== null ? (int) $trx->total : $computedTotal;

        return view('kasir.riwayat_detail', [
            'trx' => $trx,
            'latestPayment' => $latestPayment,
            'subtotal' => $subtotal,
            'discountPercent' => $discountPercent,
            'discountAmount' => $discountAmount,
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

        $ids = array_values(array_unique(array_map('strval', $payload['ids'])));
        sort($ids, SORT_STRING);

        try {
            \DB::transaction(function () use ($ids, $settledStatuses, $deleteAllowedStatuses) {
                $hints = TransaksiPenjualan::whereIn('id_transaksi', $ids)->get();
                app(\App\Services\ClinicalSaleClaimService::class)->lockSources($hints->pluck('id_rme')->filter()->all(), $hints->pluck('id_eresep')->filter()->all());
                $transactions = TransaksiPenjualan::whereIn('id_transaksi', $ids)
                    ->orderBy('id_transaksi')
                    ->lockForUpdate()
                    ->get();

                if ($transactions->count() !== count($ids)) {
                    throw new \RuntimeException('Sebagian transaksi tidak ditemukan. Tidak ada transaksi yang dihapus.');
                }

                $postedIds = JurnalEntry::where('ref_type', 'revenue')
                    ->whereIn('ref_id', $ids)
                    ->pluck('ref_id')
                    ->flip();
                $transactions->load(['pembayarans' => function ($query) {
                    $query->latest('created_at');
                }]);

                foreach ($transactions as $trx) {
                    app(\App\Services\Kasir\PosCartService::class)->assertNotFinalized($trx);
                    app(\App\Services\ClinicalSaleClaimService::class)->assertCancellable($trx);
                    $latestPayment = $trx->pembayarans->first();
                    $status = $latestPayment?->status_pembayaran ?? 'draft';
                    $forbidden = $postedIds->has($trx->id_transaksi)
                        || $trx->status_pembayaran !== 'unpaid'
                        || in_array($status, $settledStatuses, true)
                        || ! in_array($status, $deleteAllowedStatuses, true);

                    if ($forbidden) {
                        throw new \RuntimeException('Terdapat transaksi yang sudah diposting atau tidak diizinkan untuk dihapus. Tidak ada transaksi yang dihapus.');
                    }
                }

                $transactions->each->delete();
            });
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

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
