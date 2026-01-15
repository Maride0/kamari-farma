<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LaporanPenjualanController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $this->buildReportFilters($request);
        $query = TransaksiPenjualan::query()
            ->with([
                'detailTransaksis.item',
                'pembayarans' => fn ($query) => $query->latest('created_at'),
            ]);

        if ($filters['from']) {
            $query->where('tgl_transaksi', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if ($filters['to']) {
            $query->where('tgl_transaksi', '<=', Carbon::parse($filters['to'])->toDateString());
        }
        if ($filters['method']) {
            $query->whereHas('pembayarans', function ($sub) use ($filters) {
                $sub->where('metode_pembayaran', $filters['method']);
            });
        }
        if ($filters['q']) {
            $keyword = $filters['q'];
            $query->where(function ($sub) use ($keyword) {
                $sub->where('no_transaksi', 'like', "%{$keyword}%")
                    ->orWhere('id_transaksi', 'like', "%{$keyword}%");
            });
        }

        $query->orderByDesc('tgl_transaksi')->orderByDesc('created_at');

        $transactions = $query->paginate(25)->withQueryString();
        $paymentService = app(PaymentService::class);

        $transactions->getCollection()->transform(function ($trx) use ($paymentService) {
            $totals = $paymentService->calculateTotals($trx);
            $trx->jumlah_bruto = $totals['subtotal'];
            $trx->ppn = $totals['ppn'];
            $trx->jumlah_neto = $totals['total'];
            $trx->metode = $trx->pembayarans->first()?->metode_pembayaran ?? '-';
            $trx->jenis_transaksi = $this->resolveJenisTransaksi($trx);

            return $trx;
        });

        return view('kasir.laporan.penjualan', [
            'transactions' => $transactions,
            'filters' => $filters,
        ]);
    }

    private function buildReportFilters(Request $request): array
    {
        $from = $this->parseDate($request->query('from'));
        $to = $this->parseDate($request->query('to'));

        $method = $request->query('method');
        if (! in_array($method, ['cash', 'qris'], true)) {
            $method = null;
        }

        return [
            'q' => trim((string) $request->query('q', '')) ?: null,
            'from' => $from,
            'to' => $to,
            'method' => $method,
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

    private function resolveJenisTransaksi(TransaksiPenjualan $trx): string
    {
        $items = $trx->detailTransaksis->map(fn ($detail) => $detail->item?->tipe_item)->filter();
        if ($items->isEmpty()) {
            return '-';
        }

        $unique = $items->unique()->values();
        if ($unique->count() === 1) {
            return $unique->first() === 'jasa' ? 'Jasa Dokter' : 'Obat';
        }

        return 'Campuran';
    }
}
