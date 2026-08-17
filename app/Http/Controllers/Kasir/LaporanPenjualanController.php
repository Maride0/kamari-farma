<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPenjualan;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class LaporanPenjualanController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $this->buildReportFilters($request);
        $baseQuery = $this->buildReportQuery($filters);
        $transactions = (clone $baseQuery)->paginate(25)->withQueryString();
        $this->applyReportFields($transactions->getCollection());

        $transactionsAll = (clone $baseQuery)->get();
        $this->applyReportFields($transactionsAll);
        $this->applyPdfFields($transactionsAll);
        [$dailyLabel, $dailyTotals] = $this->buildDailySummary($filters, $transactionsAll);
        [$monthLabel, $monthTotals] = $this->buildMonthSummary($filters, $transactionsAll);

        return view('kasir.laporan.penjualan', [
            'transactions' => $transactions,
            'filters' => $filters,
            'dailyLabel' => $dailyLabel,
            'dailyTotals' => $dailyTotals,
            'monthLabel' => $monthLabel,
            'monthTotals' => $monthTotals,
        ]);
    }

    public function cetak(Request $request)
    {
        $filters = $this->buildReportFilters($request);

        $transactions = $this->buildReportQuery($filters)->get();

        // Screen fields (jumlah_bruto/ppn/jumlah_neto/metode/jenis_transaksi)
        $this->applyReportFields($transactions);

        // PDF-only fields (pdf_total/pdf_total_bersih) so PDF matches accounting meaning:
        // Total = gross receipt (includes PPN), Total Bersih = Total - PPN
        $this->applyPdfFields($transactions);

        $periodLabel = $this->buildPeriodLabel($filters);

        [$dailyLabel, $dailyTotals] = $this->buildDailySummary($filters, $transactions);
        [$monthLabel, $monthTotals] = $this->buildMonthSummary($filters, $transactions);

        $viewData = [
            'transactions' => $transactions,
            'filters' => $filters,
            'periodLabel' => $periodLabel,
            'dailyLabel' => $dailyLabel,
            'dailyTotals' => $dailyTotals,
            'monthLabel' => $monthLabel,
            'monthTotals' => $monthTotals,
        ];

        // Render as HTML if DomPDF wrapper isn't bound (handy for debugging)
        if (! app()->bound('dompdf.wrapper')) {
            return view('kasir.laporan.penjualan-pdf', $viewData);
        }

        $pdf = app('dompdf.wrapper')
            ->loadView('kasir.laporan.penjualan-pdf', $viewData)
            ->setPaper('A4', 'portrait');

        return $pdf->stream('laporan-penjualan.pdf');
    }

    /**
     * Build filters from request (keep existing parameter names: from, to, method, q).
     */
    protected function buildReportFilters(Request $request): array
    {
        return [
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'method' => $request->query('method'),
            'q' => $request->query('q'),
        ];
    }

    /**
     * Reuse the same query/filter logic for screen and PDF.
     * Adjust relationships/column names to match your actual models if needed.
     */
    protected function buildReportQuery(array $filters): Builder
    {
        $query = TransaksiPenjualan::query()
            ->with([
                'detailTransaksis.item',
                'pembayarans' => fn ($q) => $q->latest('created_at'),
            ]);

        // Date filters
        if (! empty($filters['from'])) {
            $query->whereDate('tgl_transaksi', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('tgl_transaksi', '<=', $filters['to']);
        }

        // Method filter (expects existing values used by your app, e.g. "qris" / "cash")
        if (! empty($filters['method'])) {
            $method = (string) $filters['method'];
            $query->whereHas('pembayarans', function ($q) use ($method) {
                $q->where(function ($sub) use ($method) {
                    $sub->where('metode_pembayaran', $method)
                        ->orWhere('metode', $method)
                        ->orWhere('payment_method', $method)
                        ->orWhere('channel', $method);
                });
            });
        }

        // Keyword filter (No transaksi / invoice / etc — keep minimal)
        if (! empty($filters['q'])) {
            $kw = trim((string) $filters['q']);
            $query->where(function ($q) use ($kw) {
                $q->where('no_transaksi', 'like', "%{$kw}%");
                // Add more fields if your system uses them:
                // $q->orWhere('invoice', 'like', "%{$kw}%");
                // $q->orWhere('id_transaksi', 'like', "%{$kw}%");
            });
        }

        return $query->orderByDesc('tgl_transaksi')->orderByDesc('created_at');
    }

    /**
     * Populate fields used by the SCREEN and also reused by PDF:
     * - jenis_transaksi
     * - metode (latest pembayaran)
     * - jumlah_bruto, ppn, jumlah_neto (from PaymentService totals)
     */
    protected function applyReportFields(Collection $transactions): void
    {
        $transactions->loadMissing(['detailTransaksis.item', 'pembayarans']);
        $paymentService = app(PaymentService::class);

        $transactions->transform(function ($trx) use ($paymentService) {
            // Resolve metode pembayaran from latest pembayaran relation (if present)
            $latestPayment = $trx->pembayarans
                ->sortByDesc(function ($payment) {
                    return $payment->tgl_pembayaran ?? $payment->created_at ?? null;
                })
                ->first()
                ?? $trx->pembayarans()
                    ->orderByDesc('tgl_pembayaran')
                    ->orderByDesc('created_at')
                    ->first();

            $trx->metode = $latestPayment
                ? (data_get($latestPayment, 'metode')
                    ?? data_get($latestPayment, 'metode_pembayaran')
                    ?? data_get($latestPayment, 'payment_method')
                    ?? data_get($latestPayment, 'channel')
                    ?? '-')
                : '-';

            // Rule: single tipe_item=jasa => Jasa Dokter; single non-jasa => Obat; mixed => Campuran.
            $trx->jenis_transaksi = $this->resolveJenisTransaksi($trx);

            // Calculate totals using your PaymentService (per your audit evidence)
            // totals = ['subtotal' => ..., 'ppn' => ..., 'total' => ...]
            $totals = $paymentService->calculateTotals($trx);

            $trx->jumlah_bruto = (int) ($totals['subtotal'] ?? 0); // DPP (without PPN)
            $trx->ppn = (int) ($totals['ppn'] ?? 0);
            $trx->jumlah_neto = (int) ($totals['total'] ?? 0);     // gross receipt (includes PPN)

            return $trx;
        });
    }

    /**
     * PDF-only mapping:
     * - Total = gross receipt (jumlah_neto)
     * - Total Bersih = Total - PPN
     * This matches the accounting flow in your “aliran data”.
     */
    protected function applyPdfFields(Collection $transactions): void
    {
        $transactions->transform(function ($trx) {
            $gross = (int) ($trx->jumlah_neto ?? 0);  // includes PPN
            $ppn = (int) ($trx->ppn ?? 0);

            $trx->pdf_total = $gross > 0
                ? $gross
                : (int) ($trx->jumlah_bruto ?? 0) + $ppn;

            $trx->pdf_total_bersih = max($trx->pdf_total - $ppn, 0);

            return $trx;
        });
    }

    /**
     * Periode label for PDF header.
     */
    protected function buildPeriodLabel(array $filters): string
    {
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from']) : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to']) : null;

        if ($from && $to) {
            return $from->format('d/m/Y').' - '.$to->format('d/m/Y');
        }

        if ($from && ! $to) {
            return $from->format('d/m/Y').' - Sekarang';
        }

        if (! $from && $to) {
            return 'Sampai '.$to->format('d/m/Y');
        }

        return 'Semua Periode';
    }

    /**
     * Anchor date rules:
     * - If from==to: that day
     * - Else: latest transaction date within the filtered dataset
     */
    protected function resolveAnchorDate(array $filters, Collection $transactions): ?Carbon
    {
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from']) : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to']) : null;

        if ($from && $to && $from->isSameDay($to)) {
            return $from->startOfDay();
        }

        if ($transactions->isEmpty()) {
            return null;
        }

        $max = $transactions
            ->map(fn ($t) => $t->tgl_transaksi ? Carbon::parse($t->tgl_transaksi)->startOfDay() : null)
            ->filter()
            ->max();

        return $max ? Carbon::parse($max)->startOfDay() : null;
    }

    /**
     * Daily summary that DOES NOT use "today()".
     * Uses anchor date derived from the filtered dataset.
     */
    protected function buildDailySummary(array $filters, Collection $transactions): array
    {
        $anchor = $this->resolveAnchorDate($filters, $transactions);

        if (! $anchor) {
            return ['Total Penjualan Hari Ini', ['total' => 0, 'ppn' => 0, 'total_bersih' => 0]];
        }

        $rows = $transactions->filter(function ($trx) use ($anchor) {
            if (! $trx->tgl_transaksi) {
                return false;
            }
            return Carbon::parse($trx->tgl_transaksi)->isSameDay($anchor);
        });

        // If you want to avoid debate in sidang, use a date-based label instead:
        // $label = 'Total Penjualan Tanggal '.$anchor->format('d/m/Y');
        $label = 'Total Penjualan Hari Ini';

        return [$label, $this->summarizePdfTotals($rows)];
    }

    /**
     * Month summary:
     * - If explicit range spans multiple months => "Total Penjualan Periode" = all rows
     * - Else => summarize anchor month (month of anchor date)
     */
    protected function buildMonthSummary(array $filters, Collection $transactions): array
    {
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from']) : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to']) : null;

        if ($from && $to && ! $from->isSameMonth($to)) {
            return ['Total Penjualan Periode', $this->summarizePdfTotals($transactions)];
        }

        $anchor = $this->resolveAnchorDate($filters, $transactions);

        if (! $anchor) {
            return ['Total Penjualan Bulan', ['total' => 0, 'ppn' => 0, 'total_bersih' => 0]];
        }

        $rows = $transactions->filter(function ($trx) use ($anchor) {
            if (! $trx->tgl_transaksi) {
                return false;
            }
            return Carbon::parse($trx->tgl_transaksi)->isSameMonth($anchor);
        });

        $label = 'Total Penjualan Bulan '.$anchor->translatedFormat('F Y');

        return [$label, $this->summarizePdfTotals($rows)];
    }

    /**
     * Summarize totals for PDF keys used in the Blade view.
     */
    protected function summarizePdfTotals(Collection $transactions): array
    {
        return [
            'total' => (int) $transactions->sum('pdf_total'),
            'ppn' => (int) $transactions->sum('ppn'),
            'total_bersih' => (int) $transactions->sum('pdf_total_bersih'),
        ];
    }

    protected function resolveJenisTransaksi(TransaksiPenjualan $trx): string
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
