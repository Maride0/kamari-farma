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

            // Keep an unpaginated copy for the opening-balance query. Laravel's
            // paginate() adds the current page offset/limit to its builder.
            $filteredQuery = clone $baseQuery;
            $entries = $baseQuery->paginate(50)->withQueryString();

            if ($entries->count() > 0) {
                $first = $entries->first();
                $prior = $filteredQuery
                    ->where(function ($query) use ($first) {
                        $query->where('tgl_jurnal', '<', $first->tgl_jurnal)
                            ->orWhere(function ($sub) use ($first) {
                                $sub->where('tgl_jurnal', $first->tgl_jurnal)
                                    ->where('id', '<', $first->id);
                            });
                    })
                    ->get();

                $running = $this->sumNet($prior, $normalBalance);
                foreach ($entries as $entry) {
                    $running += $this->runningDelta($entry, $normalBalance);
                    $runningBalances[$entry->id] = $running;
                }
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
        $rows = $this->buildCurrentDoctorHonorRows($filters);
        $transactions = $this->paginateJasaDokterRows($rows, $request);

        return view('admin.laporan.jasa-dokter', [
            'transactions' => $transactions,
            'filters' => $filters,
            'dailyLabel' => 'Honor Timbul Periode',
            'dailyTotal' => (int) $rows->sum('honor_timbul'),
            'monthLabel' => 'Sisa Utang Honor',
            'monthTotal' => (int) $rows->sum('sisa_honor'),
        ]);
    }

    public function laporanJasaDokterCetak(Request $request)
    {
        $filters = $this->buildReportFilters($request);
        $rows = $this->buildCurrentDoctorHonorRows($filters);

        $viewData = [
            'transactions' => $rows,
            'filters' => $filters,
            'dailyLabel' => 'Honor Timbul Periode',
            'dailyTotal' => (int) $rows->sum('honor_timbul'),
            'monthLabel' => 'Sisa Utang Honor',
            'monthTotal' => (int) $rows->sum('sisa_honor'),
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
