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

        $operational = $this->buildOperationalSummaries($filters, $baseQuery);
        $accounting = $this->buildAccountingSummary($filters);

        return view('kasir.laporan.penjualan', [
            'transactions' => $transactions,
            'filters' => $filters,
            'accounting' => $accounting,
            'periodLabel' => $this->buildPeriodLabel($filters),
            ...$operational,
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
            'accounting' => $this->buildAccountingSummary($filters),
            'billTotal' => $transactions->sum('jumlah_neto'),
            'dailyLabel' => $dailyLabel,
            'dailyTotals' => $dailyTotals,
            'monthLabel' => $monthLabel,
            'monthTotals' => $monthTotals,
        ];

        // Render as HTML if DomPDF wrapper isn't bound (handy for debugging)
        if (! app()->bound('dompdf.wrapper')) {
            return view('kasir.laporan.penjualan-pdf', $viewData);
        }

        $pdf = app(\App\Services\SalesReportPdfLayout::class)->render('kasir.laporan.penjualan-pdf', $viewData);

        return $pdf->stream('laporan-pendapatan.pdf');
    }

    /**
     * Build filters from request (keep existing parameter names: from, to, method, q).
     */
    protected function buildReportFilters(Request $request): array
    {
        $rules = ['from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['nullable', 'in:cash,qris'], 'q' => ['nullable', 'string', 'max:100']];
        if ($request->filled('from')) {
            $rules['to'][] = 'after_or_equal:from';
        }
        $request->validate($rules, [
            'from.date_format' => 'Tanggal awal harus berformat YYYY-MM-DD.',
            'to.date_format' => 'Tanggal akhir harus berformat YYYY-MM-DD.',
            'to.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal awal.',
            'method.in' => 'Metode pembayaran harus Tunai atau QRIS.',
            'q.max' => 'Pencarian maksimal 100 karakter.',
        ]);

        return [
            'from' => $request->query('from'), 'to' => $request->query('to'),
            'method' => $request->query('method'), 'q' => $request->query('q'),
        ];
    }

    /**
     * Reuse the same query/filter logic for screen and PDF.
     * Adjust relationships/column names to match your actual models if needed.
     */
    protected function buildReportQuery(array $filters): Builder
    {
        $payments = $this->buildCanonicalPayments($filters);

        return TransaksiPenjualan::query()
            ->joinSub((clone $payments)->select('p.id_transaksi', 'p.id_pembayaran', 'p.tgl_pembayaran'), 'report_payment',
                'report_payment.id_transaksi', '=', 'transaksi_penjualans.id_transaksi')
            ->select('transaksi_penjualans.*', 'report_payment.id_pembayaran as report_canonical_payment_id')
            ->with(['detailTransaksis', 'pembayarans' => fn ($q) => $q->whereIn('id_pembayaran',
                (clone $payments)->select('p.id_pembayaran'))])
            ->orderByDesc('report_payment.tgl_pembayaran')->orderByDesc('report_payment.id_pembayaran');
    }

    protected function buildCanonicalPayments(array $filters): \Illuminate\Database\Query\Builder
    {
        $payments = app(\App\Services\CanonicalSuccessfulPayments::class)->query();
        if (! empty($filters['from'])) {
            $payments->where('p.tgl_pembayaran', '>=', Carbon::parse($filters['from'], 'Asia/Jakarta')->startOfDay()->format('Y-m-d H:i:s'));
        }
        if (! empty($filters['to'])) {
            $payments->where('p.tgl_pembayaran', '<', Carbon::parse($filters['to'], 'Asia/Jakarta')->addDay()->startOfDay()->format('Y-m-d H:i:s'));
        }
        if (! empty($filters['method'])) {
            $payments->where('p.metode_pembayaran', $filters['method']);
        }
        $transactions = TransaksiPenjualan::query()->select('id_transaksi');
        if (filled($filters['q'] ?? null)) {
            $transactions->where('no_transaksi', 'like', '%'.trim($filters['q']).'%');
        }
        $payments->whereIn('p.id_transaksi', $transactions);

        return $payments;
    }

    /** Stream operational totals in bounded batches, retaining TransactionTotalService calculations. */
    protected function buildOperationalSummaries(array $filters, Builder $query): array
    {
        $latest = $this->buildCanonicalPayments($filters)->max('p.tgl_pembayaran');
        $context = $latest ? collect([(new TransaksiPenjualan)->forceFill(['report_payment_at' => $latest])]) : collect();
        [$dailyLabel, $dailyTotals] = $this->buildDailySummary($filters, $context);
        [$monthLabel, $monthTotals] = $this->buildMonthSummary($filters, $context);
        $anchor = $this->resolveAnchorDate($filters, $context);
        $allMonths = ! empty($filters['from']) && ! empty($filters['to'])
            && ! Carbon::parse($filters['from'])->isSameMonth(Carbon::parse($filters['to']));
        $billTotal = 0;
        (clone $query)->reorder()->chunkById(250, function ($rows) use (&$dailyTotals, &$monthTotals, &$billTotal, $anchor, $allMonths) {
            $this->applyReportFields($rows);
            foreach ($rows as $row) {
                $billTotal += $row->jumlah_neto;
                $date = Carbon::parse($row->report_payment_at);
                $amounts = ['subtotal' => $row->jumlah_bruto, 'diskon' => $row->diskon_laporan, 'ppn' => $row->ppn, 'total' => $row->jumlah_neto];
                foreach ($amounts as $key => $amount) {
                    if ($anchor && $date->isSameDay($anchor)) {
                        $dailyTotals[$key] += $amount;
                    }
                    if ($allMonths || ($anchor && $date->isSameMonth($anchor))) {
                        $monthTotals[$key] += $amount;
                    }
                }
            }
        }, 'transaksi_penjualans.id_transaksi', 'id_transaksi');

        return compact('dailyLabel', 'dailyTotals', 'monthLabel', 'monthTotals', 'billTotal');
    }

    protected function buildAccountingSummary(array $filters): array
    {
        return app(\App\Services\AdminRevenueAnalyticsService::class)->summarizePayments($this->buildCanonicalPayments($filters));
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
        $transactions->loadMissing(['detailTransaksis', 'pembayarans']);
        $paymentService = app(PaymentService::class);

        $transactions->transform(function ($trx) use ($paymentService) {
            // Resolve metode pembayaran from latest pembayaran relation (if present)
            $latestPayment = $trx->pembayarans
                ->filter(fn ($payment) => $this->isSuccessfulPayment($payment))
                ->sortBy([['tgl_pembayaran', 'desc'], ['created_at', 'desc'], ['id_pembayaran', 'desc']])
                ->first()
                ?? $trx->pembayarans()->whereIn('id_pembayaran', app(\App\Services\CanonicalSuccessfulPayments::class)->query()
                    ->select('p.id_pembayaran')->where('p.id_transaksi', $trx->id_transaksi))->first();

            $trx->metode = $latestPayment
                ? (data_get($latestPayment, 'metode')
                    ?? data_get($latestPayment, 'metode_pembayaran')
                    ?? data_get($latestPayment, 'payment_method')
                    ?? data_get($latestPayment, 'channel')
                    ?? '-')
                : '-';
            $trx->report_payment_id = $latestPayment?->id_pembayaran;
            $trx->report_payment_gross = $latestPayment?->gross_amount;
            $trx->report_payment_at = $latestPayment?->tgl_pembayaran;

            // Historical component labels never read the current Item master.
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
            return ['Total Transaksi Terbayar — Tanggal tidak tersedia', ['subtotal' => 0, 'diskon' => 0, 'ppn' => 0, 'total' => 0]];
        }

        $rows = $transactions->filter(function ($trx) use ($anchor) {
            if (! $trx->report_payment_at) {
                return false;
            }

            return Carbon::parse($trx->report_payment_at)->isSameDay($anchor);
        });

        $label = 'Total Transaksi Terbayar — '.$anchor->format('d/m/Y');

        return [$label, $this->summarizePdfTotals($rows)];
    }

    /**
     * Month summary:
     * - If explicit range spans multiple months => all rows are summarized under the explicit payment period
     * - Else => summarize anchor month (month of anchor date)
     */
    protected function buildMonthSummary(array $filters, Collection $transactions): array
    {
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from']) : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to']) : null;

        if ($from && $to && ! $from->isSameMonth($to)) {
            return ['Total Transaksi Terbayar — '.$this->buildPeriodLabel($filters), $this->summarizePdfTotals($transactions)];
        }

        $anchor = $this->resolveAnchorDate($filters, $transactions);

        if (! $anchor) {
            return ['Total Transaksi Terbayar — Periode tidak tersedia', ['subtotal' => 0, 'diskon' => 0, 'ppn' => 0, 'total' => 0]];
        }

        $rows = $transactions->filter(function ($trx) use ($anchor) {
            if (! $trx->report_payment_at) {
                return false;
            }

            return Carbon::parse($trx->report_payment_at)->isSameMonth($anchor);
        });

        $label = 'Total Transaksi Terbayar — '.$anchor->copy()->locale('id')->translatedFormat('F Y');

        if (($from && $from->greaterThan($anchor->copy()->startOfMonth()))
            || ($to && $to->lessThan($anchor->copy()->endOfMonth()->startOfDay()))) {
            $label .= ' (bagian bulan sesuai filter tanggal)';
        }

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
        return app(\App\Services\RevenueReportCategoryPresenter::class)->describe($trx->detailTransaksis);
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
