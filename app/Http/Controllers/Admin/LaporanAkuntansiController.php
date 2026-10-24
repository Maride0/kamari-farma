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

        $pdf = app(\App\Services\GeneralJournalPdfLayout::class)->render('admin.laporan.jurnal-umum-pdf', $viewData);

        return $pdf->stream('jurnal-umum.pdf');
    }

    public function bukuBesar(Request $request): View
    {
        return view('admin.laporan.buku-besar', $this->buildAdminLedgerPayload($this->buildFilters($request), true));
    }

    public function bukuBesarCetak(Request $request)
    {
        $request->validate([
            'kode_akun' => ['required', 'string', \Illuminate\Validation\Rule::in(
                \App\Models\Coa::pluck('kode_akun')->push('all')->all()
            )],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], [
            'kode_akun.required' => 'Pilih akun yang akan dicetak.',
            'kode_akun.in' => 'Akun yang dipilih tidak tersedia.',
            'from.required' => 'Pilih tanggal awal laporan.',
            'from.date_format' => 'Tanggal awal laporan tidak valid.',
            'to.required' => 'Pilih tanggal akhir laporan.',
            'to.date_format' => 'Tanggal akhir laporan tidak valid.',
            'to.after_or_equal' => 'Tanggal akhir harus sama atau setelah tanggal awal.',
        ]);
        $filters = $this->buildFilters($request);
        if ($filters['kode_akun'] === 'all') {
            // Select sections only. Each section reuses the unchanged single-account ledger calculation.
            $movements = \App\Models\JurnalEntry::query()->whereBetween('tgl_jurnal', [$filters['from'], $filters['to']]);
            $movements = $this->applyLedgerSearch($movements, $filters['q']);
            $accounts = \App\Models\Coa::whereIn('kode_akun', $movements->select('kode_akun'))->orderBy('kode_akun')->get();
            $sections = $accounts->map(fn ($account) => $this->buildAdminLedgerPayload(
                array_replace($filters, ['kode_akun' => $account->kode_akun]), false
            ))->all();
            $document = ['filters' => $filters, 'sections' => $sections];
        } else {
            $document = $this->buildAdminLedgerPayload($filters, false);
        }

        return app(\App\Services\GeneralLedgerPdfLayout::class)->render($document)->stream('buku-besar.pdf');
    }

    /** Same filtered ledger and balance calculation for HTML and full-dataset PDF. */
    protected function buildAdminLedgerPayload(array $filters, bool $paginate): array
    {
        $coas = $this->fetchCoas();
        $selectedCoa = null;
        $normalBalance = 'D';
        if ($filters['kode_akun']) {
            $selectedCoa = \App\Models\Coa::with('header')->whereKey($filters['kode_akun'])->first();
            $normalBalance = $selectedCoa?->normalBalance() ?? 'D';
        }

        $entries = collect();
        $runningBalances = [];
        $ledgerReferences = [];

        if ($filters['kode_akun']) {
            $baseQuery = \App\Models\JurnalEntry::with('coa')->where('kode_akun', $filters['kode_akun']);

            if ($filters['from']) {
                $baseQuery->where('tgl_jurnal', '>=', \Carbon\Carbon::parse($filters['from'])->toDateString());
            }
            if ($filters['to']) {
                $baseQuery->where('tgl_jurnal', '<=', \Carbon\Carbon::parse($filters['to'])->toDateString());
            }

            $baseQuery = $this->applyLedgerSearch($baseQuery, $filters['q']);

            $baseQuery->orderBy('tgl_jurnal')
                ->orderBy('id');

            // Keep an unpaginated copy for the opening-balance query. Laravel's
            // paginate() adds the current page offset/limit to its builder.
            $filteredQuery = clone $baseQuery;
            $entries = $paginate ? $baseQuery->paginate(50)->withQueryString() : $baseQuery->get();
            $ledgerReferences = $this->buildLedgerReferences($entries);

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

        return [
            'filters' => $filters,
            'coas' => $coas,
            'entries' => $entries,
            'runningBalances' => $runningBalances,
            'selectedCoa' => $selectedCoa,
            'normalBalance' => $normalBalance,
            'ledgerReferences' => $ledgerReferences,
        ];
    }

    public function laporanJasaDokter(Request $request): View
    {
        $filters = $this->buildReportFilters($request);
        // Read the summary and details together; no settlement/accounting writes.
        [$rows, $transactions, $reconciliations] = \Illuminate\Support\Facades\DB::transaction(function () use ($filters, $request) {
            $rows = $this->buildCurrentDoctorHonorRows($filters);
            $transactions = $this->paginateJasaDokterRows($rows, $request);
            $reconciliations = app(\App\Services\DoctorHonorReconciliationService::class)->forReportRows(
                $transactions->getCollection(), $filters['year'], $filters['month']
            );

            return [$rows, $transactions, $reconciliations];
        });

        return view('admin.laporan.jasa-dokter', [
            'transactions' => $transactions,
            'reconciliations' => $reconciliations,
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
