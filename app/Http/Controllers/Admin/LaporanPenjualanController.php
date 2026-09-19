<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Kasir\LaporanPenjualanController as KasirLaporanPenjualanController;
use App\Models\JurnalEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class LaporanPenjualanController extends KasirLaporanPenjualanController
{
    public function index(Request $request): View
    {
        $filters = $this->buildReportFilters($request);
        $baseQuery = $this->buildReportQuery($filters);
        $transactions = (clone $baseQuery)->paginate(25)->withQueryString();
        $this->applyReportFields($transactions->getCollection());
        $this->applyPayoutFields($transactions->getCollection());

        $transactionsAll = (clone $baseQuery)->get();
        $this->applyReportFields($transactionsAll);
        $this->applyPdfFields($transactionsAll);
        [$dailyLabel, $dailyTotals] = $this->buildDailySummary($filters, $transactionsAll);
        [$monthLabel, $monthTotals] = $this->buildMonthSummary($filters, $transactionsAll);

        return view('admin.laporan.penjualan', [
            'transactions' => $transactions,
            'filters' => $filters,
            'dailyLabel' => $dailyLabel,
            'dailyTotals' => $dailyTotals,
            'monthLabel' => $monthLabel,
            'monthTotals' => $monthTotals,
        ]);
    }

    /**
     * Add only the payment state needed by the existing admin report action.
     * Monetary report fields remain owned by the parent controller.
     */
    protected function applyPayoutFields(Collection $transactions): void
    {
        $paymentIds = $transactions
            ->flatMap(fn ($trx) => $trx->pembayarans)
            ->pluck('id_pembayaran')
            ->filter()
            ->values();

        $payoutJournalIds = $paymentIds->isEmpty()
            ? collect()
            : JurnalEntry::query()
                ->where('ref_type', 'qris_payout')
                ->whereIn('ref_id', $paymentIds)
                ->pluck('ref_id')
                ->flip();

        $transactions->transform(function ($trx) use ($payoutJournalIds) {
            $payment = $trx->pembayarans
                ->sortByDesc(fn ($candidate) => $candidate->tgl_pembayaran ?? $candidate->created_at ?? null)
                ->first();

            $isQris = $payment?->metode_pembayaran === 'qris';
            $isPaidByCustomer = $payment?->status_pembayaran === 'paid_by_customer';
            $hasValidNet = (int) ($payment?->net_amount ?? 0) > 0;
            $hasPayoutJournal = $payment
                ? $payoutJournalIds->has($payment->id_pembayaran)
                : false;

            $trx->payoutPaymentId = $payment?->id_pembayaran;
            $trx->payoutPaymentMethod = $payment?->metode_pembayaran;
            $trx->payoutPaymentStatus = $payment?->status_pembayaran;
            $trx->payoutPaymentNetAmount = (int) ($payment?->net_amount ?? 0);
            $trx->qrisPayoutSettled = $isQris
                && ($payment?->status_pembayaran === 'settled_to_bank' || $hasPayoutJournal);
            $trx->qrisPayoutEligible = $isQris
                && $isPaidByCustomer
                && $hasValidNet
                && ! $hasPayoutJournal;

            return $trx;
        });
    }

    public function cetak(Request $request)
    {
        $filters = $this->buildReportFilters($request);

        $transactions = $this->buildReportQuery($filters)->get();

        $this->applyReportFields($transactions);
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

        if (! app()->bound('dompdf.wrapper')) {
            return view('admin.laporan.penjualan-pdf', $viewData);
        }

        $pdf = app('dompdf.wrapper')
            ->loadView('admin.laporan.penjualan-pdf', $viewData)
            ->setPaper('A4', 'portrait');

        return $pdf->stream('laporan-penjualan.pdf');
    }
}
