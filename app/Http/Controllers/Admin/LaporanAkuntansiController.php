<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Kasir\LaporanAkuntansiController as KasirLaporanAkuntansiController;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LaporanAkuntansiController extends KasirLaporanAkuntansiController
{
    public function jurnalUmum(Request $request): View
    {
        $filters = $this->buildFilters($request);
        $payload = $this->buildJurnalUmumPayload($filters, true);
        $coas = $this->fetchCoas();

        return view('admin.laporan.jurnal-umum', [
            'groups' => $payload['groups'],
            'entriesByGroup' => $payload['entriesByGroup'],
            'groupTotals' => $payload['groupTotals'],
            'references' => $payload['references'],
            'groupDisplays' => $payload['groupDisplays'],
            'filters' => $filters,
            'coas' => $coas,
        ]);
    }

    public function jurnalUmumCetak(Request $request)
    {
        $filters = $this->buildFilters($request);
        $payload = $this->buildJurnalUmumPayload($filters, false);

        $viewData = [
            'groups' => $payload['groups'],
            'entriesByGroup' => $payload['entriesByGroup'],
            'groupTotals' => $payload['groupTotals'],
            'references' => $payload['references'],
            'groupDisplays' => $payload['groupDisplays'],
            'filters' => $filters,
        ];

        if (! app()->bound('dompdf.wrapper')) {
            return view('admin.laporan.jurnal-umum-pdf', $viewData);
        }

        $pdf = app('dompdf.wrapper')->loadView('admin.laporan.jurnal-umum-pdf', $viewData)
            ->setPaper('A4', 'portrait');

        return $pdf->stream('jurnal-umum.pdf');
    }

    public function bukuBesar(Request $request): View
    {
        $filters = $this->buildFilters($request);
        $coas = $this->fetchCoas();
        $selectedCoa = null;
        $normalBalance = 'D';
        if ($filters['kode_akun']) {
            $selectedCoa = \App\Models\Coa::with('header')->whereKey($filters['kode_akun'])->first();
            $normalBalance = $selectedCoa?->normalBalance() ?? 'D';
        }

        $entries = collect();
        $runningBalances = [];

        if ($filters['kode_akun']) {
            $baseQuery = \App\Models\JurnalEntry::with('coa')->where('kode_akun', $filters['kode_akun']);

            if ($filters['from']) {
                $baseQuery->where('tgl_jurnal', '>=', \Carbon\Carbon::parse($filters['from'])->toDateString());
            }
            if ($filters['to']) {
                $baseQuery->where('tgl_jurnal', '<=', \Carbon\Carbon::parse($filters['to'])->toDateString());
            }

            $trxIds = [];
            $paymentIds = [];

            if ($filters['q']) {
                $keyword = $filters['q'];
                $trxQuery = \App\Models\TransaksiPenjualan::query()
                    ->where('no_transaksi', 'like', "%{$keyword}%")
                    ->orWhere('id_transaksi', 'like', "%{$keyword}%");

                if ($invoiceColumn = \App\Models\TransaksiPenjualan::invoiceColumn()) {
                    $trxQuery->orWhere($invoiceColumn, 'like', "%{$keyword}%");
                }

                $trxIds = $trxQuery->pluck('id_transaksi')->all();

                $paymentIds = \App\Models\Pembayaran::query()
                    ->where('order_id', 'like', "%{$keyword}%")
                    ->orWhere('gateway_transaction_id', 'like', "%{$keyword}%")
                    ->pluck('id_pembayaran')
                    ->all();

                $baseQuery->where(function ($query) use ($keyword, $trxIds, $paymentIds) {
                    $query->where('ref_id', 'like', "%{$keyword}%")
                        ->orWhere('assignment', 'like', "%{$keyword}%")
                        ->orWhere('keterangan', 'like', "%{$keyword}%");

                    if ($trxIds !== []) {
                        $query->orWhere(function ($sub) use ($trxIds) {
                            $sub->where('ref_type', 'revenue')
                                ->whereIn('ref_id', $trxIds);
                        });
                    }
                    if ($paymentIds !== []) {
                        $query->orWhere(function ($sub) use ($paymentIds) {
                            $sub->where('ref_type', 'payment')
                                ->whereIn('ref_id', $paymentIds);
                        });
                    }
                });
            }

            $baseQuery->orderBy('tgl_jurnal')
                ->orderBy('id');

            $entries = $baseQuery->paginate(50)->withQueryString();

            $runningBalances = [];
            $balance = 0;
            foreach ($entries as $entry) {
                $balance += $this->runningDelta($entry, $normalBalance);
                $runningBalances[$entry->id] = $balance;
            }
        }

        return view('admin.laporan.buku-besar', [
            'filters' => $filters,
            'coas' => $coas,
            'entries' => $entries,
            'runningBalances' => $runningBalances,
            'selectedCoa' => $selectedCoa,
            'normalBalance' => $normalBalance,
        ]);
    }

    public function laporanJasaDokter(Request $request): View
    {
        $filters = $this->buildReportFilters($request);
        $reportTransactions = $this->buildJasaDokterQuery($filters)->get();
        [$utangMap, $grossMap] = $this->buildJasaDokterRevenueMaps($reportTransactions);
        $rows = $this->buildJasaDokterReportRows($reportTransactions, $filters, $utangMap, $grossMap);
        $transactions = $this->paginateJasaDokterRows($rows, $request);
        [$dailyLabel, $dailyTotal] = $this->buildJasaDokterDailySummary($filters, $reportTransactions, $utangMap);
        [$monthLabel, $monthTotal] = $this->buildJasaDokterMonthSummary($filters, $reportTransactions, $utangMap);

        return view('admin.laporan.jasa-dokter', [
            'transactions' => $transactions,
            'filters' => $filters,
            'dailyLabel' => $dailyLabel,
            'dailyTotal' => $dailyTotal,
            'monthLabel' => $monthLabel,
            'monthTotal' => $monthTotal,
        ]);
    }

    public function laporanJasaDokterCetak(Request $request)
    {
        $filters = $this->buildReportFilters($request);
        $reportTransactions = $this->buildJasaDokterQuery($filters)->get();
        [$utangMap, $grossMap] = $this->buildJasaDokterRevenueMaps($reportTransactions);
        $rows = $this->buildJasaDokterReportRows($reportTransactions, $filters, $utangMap, $grossMap);

        [$dailyLabel, $dailyTotal] = $this->buildJasaDokterDailySummary($filters, $reportTransactions, $utangMap);
        [$monthLabel, $monthTotal] = $this->buildJasaDokterMonthSummary($filters, $reportTransactions, $utangMap);

        $viewData = [
            'transactions' => $rows,
            'filters' => $filters,
            'dailyLabel' => $dailyLabel,
            'dailyTotal' => $dailyTotal,
            'monthLabel' => $monthLabel,
            'monthTotal' => $monthTotal,
        ];

        if (! app()->bound('dompdf.wrapper')) {
            return view('admin.laporan.jasa-dokter-pdf', $viewData);
        }

        $pdf = app('dompdf.wrapper')
            ->loadView('admin.laporan.jasa-dokter-pdf', $viewData)
            ->setPaper('A4', 'landscape');

        return $pdf->stream('laporan-jasa-dokter.pdf');
    }

    public function bayarJasaDokter(Request $request, string $id_transaksi)
    {
        return parent::bayarJasaDokter($request, $id_transaksi);
    }

}
