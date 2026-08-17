<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Kasir\LaporanPenjualanController as KasirLaporanPenjualanController;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LaporanPenjualanController extends KasirLaporanPenjualanController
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

        return view('admin.laporan.penjualan', [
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
