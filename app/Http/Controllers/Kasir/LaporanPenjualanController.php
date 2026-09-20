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

        // Screen fields (jumlah_bruto/diskon/jumlah_neto/metode/jenis_transaksi)
        $this->applyReportFields($transactions);

        // PDF fields reuse the POS-equivalent Subtotal and Total values.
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
                'pembayarans' => function ($q) use ($filters) {
                    $this->applySuccessfulPaymentScope($q, $filters['method'] ?? null);
                    if (! empty($filters['from'])) {
                        $q->whereDate('tgl_pembayaran', '>=', $filters['from']);
                    }
                    if (! empty($filters['to'])) {
                        $q->whereDate('tgl_pembayaran', '<=', $filters['to']);
                    }
                    $q->orderByDesc('tgl_pembayaran')->orderByDesc('created_at');
                },
            ]);

        // A sale is reportable only through a successful customer payment.
        // whereHas keeps one row per transaction even if historical payment
        // attempts exist for the same transaction.
        $query->whereHas('pembayarans', function ($q) use ($filters) {
            $this->applySuccessfulPaymentScope($q, $filters['method'] ?? null);

            if (! empty($filters['from'])) {
                $q->whereDate('tgl_pembayaran', '>=', $filters['from']);
            }
            if (! empty($filters['to'])) {
                $q->whereDate('tgl_pembayaran', '<=', $filters['to']);
            }
        });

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
     * The successful customer-payment definition shared by HTML and PDF.
     */
    protected function applySuccessfulPaymentScope($query, ?string $method = null): void
    {
        $query->whereNotNull('tgl_pembayaran')
            ->where(function ($q) {
                $q->where(function ($cash) {
                    $cash->where('metode_pembayaran', 'cash')
                        ->where('status_pembayaran', 'paid_by_customer');
                })->orWhere(function ($qris) {
                    $qris->where('metode_pembayaran', 'qris')
                        ->whereIn('status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                });
            });

        if ($method !== null && in_array($method, ['cash', 'qris'], true)) {
            $query->where('metode_pembayaran', $method);
        }
    }

    /**
     * Populate fields used by the SCREEN and also reused by PDF:
     * - jenis_transaksi
     * - metode (latest pembayaran)
     * - jumlah_bruto, diskon, jumlah_neto (from PaymentService totals)
     */
    protected function applyReportFields(Collection $transactions): void
    {
        $transactions->loadMissing(['detailTransaksis.item', 'pembayarans']);
        $paymentService = app(PaymentService::class);

        $transactions->transform(function ($trx) use ($paymentService) {
            // Resolve metode pembayaran from latest pembayaran relation (if present)
            $latestPayment = $trx->pembayarans
                ->filter(fn ($payment) => $this->isSuccessfulPayment($payment))
                ->sortByDesc(function ($payment) {
                    return $payment->tgl_pembayaran ?? $payment->created_at ?? null;
                })
                ->first()
                ?? $trx->pembayarans()
                    ->where(function ($q) {
                        $this->applySuccessfulPaymentScope($q);
                    })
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
            $trx->report_payment_at = $latestPayment?->tgl_pembayaran;

            // Rule: single tipe_item=jasa => Jasa Dokter; single non-jasa => Obat; mixed => Campuran.
            $trx->jenis_transaksi = $this->resolveJenisTransaksi($trx);

            // Calculate totals using your PaymentService (per your audit evidence)
            // totals = ['subtotal' => ..., 'diskon' => ..., 'total' => ...]
            $totals = $paymentService->calculateTotals($trx);

            $trx->jumlah_bruto = (int) ($totals['subtotal'] ?? 0); // Subtotal before discount and PPN
            $trx->diskon_laporan = (int) ($totals['diskon'] ?? 0);
            $trx->ppn = 0;
            $trx->jumlah_neto = (int) ($totals['total'] ?? 0);

            return $trx;
        });
    }

    /**
     * PDF mapping uses the same monetary terminology as POS.
     */
    protected function applyPdfFields(Collection $transactions): void
    {
        $transactions->transform(function ($trx) {
            $trx->pdf_subtotal = (int) ($trx->jumlah_bruto ?? 0);
            $trx->pdf_total = (int) ($trx->jumlah_neto ?? 0);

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
            ->map(fn ($t) => $t->report_payment_at ? Carbon::parse($t->report_payment_at)->startOfDay() : null)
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
            return ['Total Penjualan Hari Ini', ['subtotal' => 0, 'diskon' => 0, 'ppn' => 0, 'total' => 0]];
        }

        $rows = $transactions->filter(function ($trx) use ($anchor) {
            if (! $trx->report_payment_at) {
                return false;
            }
            return Carbon::parse($trx->report_payment_at)->isSameDay($anchor);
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
            return ['Total Penjualan Bulan', ['subtotal' => 0, 'diskon' => 0, 'ppn' => 0, 'total' => 0]];
        }

        $rows = $transactions->filter(function ($trx) use ($anchor) {
            if (! $trx->report_payment_at) {
                return false;
            }
            return Carbon::parse($trx->report_payment_at)->isSameMonth($anchor);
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
            'subtotal' => (int) $transactions->sum('jumlah_bruto'),
            'diskon' => (int) $transactions->sum('diskon_laporan'),
            'ppn' => (int) $transactions->sum('ppn'),
            'total' => (int) $transactions->sum('jumlah_neto'),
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

    protected function isSuccessfulPayment($payment): bool
    {
        return $payment
            && $payment->tgl_pembayaran !== null
            && (($payment->metode_pembayaran === 'cash'
                    && $payment->status_pembayaran === 'paid_by_customer')
                || ($payment->metode_pembayaran === 'qris'
                    && in_array($payment->status_pembayaran, ['paid_by_customer', 'settled_to_bank'], true)));
    }
}
