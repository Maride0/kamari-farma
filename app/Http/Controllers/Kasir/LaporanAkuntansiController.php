<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Coa;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use App\Services\DoctorFeeSettlementService;
use App\Services\GenerateJurnalService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Throwable;

class LaporanAkuntansiController extends Controller
{
    public function jurnalUmum(Request $request): View
    {
        $filters = $this->buildFilters($request);
        $payload = $this->buildJurnalUmumPayload($filters, true);

        $coas = $this->fetchCoas();

        return view('kasir.laporan.jurnal-umum', [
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
            return view('kasir.laporan.jurnal-umum-pdf', $viewData);
        }

        $pdf = app('dompdf.wrapper')->loadView('kasir.laporan.jurnal-umum-pdf', $viewData)
            ->setPaper('A4', 'portrait');

        return $pdf->stream('jurnal-umum.pdf');
    }

    public function laporanJasaDokter(Request $request): View
    {
        $filters = $this->buildReportFilters($request);
        $baseQuery = $this->buildJasaDokterQuery($filters);
        $reportTransactions = (clone $baseQuery)->get();
        [$utangMap, $grossMap] = $this->buildJasaDokterRevenueMaps($reportTransactions);
        $rows = $this->buildJasaDokterReportRows($reportTransactions, $filters, $utangMap, $grossMap);
        $transactions = $this->paginateJasaDokterRows($rows, $request);
        [$dailyLabel, $dailyTotal] = $this->buildJasaDokterDailySummary($filters, $reportTransactions, $utangMap);
        [$monthLabel, $monthTotal] = $this->buildJasaDokterMonthSummary($filters, $reportTransactions, $utangMap);

        return view('kasir.laporan.jasa-dokter', [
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
            return view('kasir.laporan.jasa-dokter-pdf', $viewData);
        }

        $pdf = app('dompdf.wrapper')
            ->loadView('kasir.laporan.jasa-dokter-pdf', $viewData)
            ->setPaper('A4', 'landscape');

        return $pdf->stream('laporan-jasa-dokter.pdf');
    }

    public function bayarJasaDokter(Request $request, string $id_transaksi)
    {
        $trx = TransaksiPenjualan::with('dokter.user')->whereKey($id_transaksi)->firstOrFail();

        $utangCode = $this->resolveCoaByName('Utang Jasa Dokter');
        $utangTotal = (int) JurnalEntry::where('ref_type', 'revenue')
            ->where('ref_id', $trx->id_transaksi)
            ->where('kode_akun', $utangCode)
            ->where('posisi_dr_cr', 'K')
            ->sum('nominal');

        $paidTotal = (int) JurnalEntry::where('ref_type', 'doctor_fee')
            ->where('ref_id', $trx->id_transaksi)
            ->where('kode_akun', $utangCode)
            ->where('posisi_dr_cr', 'D')
            ->sum('nominal');

        $remaining = $utangTotal - $paidTotal;
        if ($remaining <= 0) {
            return redirect()
                ->back()
                ->with('error', 'Pembayaran jasa dokter sudah lunas.');
        }

        app(GenerateJurnalService::class)->postDoctorFeePayment($trx, $remaining);

        return redirect()
            ->back()
            ->with('success', 'Pembayaran jasa dokter berhasil diposting.');
    }

    public function cairkanFeeDokter(Request $request)
    {
        $data = $request->validate([
            'doctor_id' => ['required', 'string', 'exists:dokters,id_dokter'],
            'amount' => ['required', 'integer', 'min:1'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = app(DoctorFeeSettlementService::class)->settle(
                $data['doctor_id'],
                $data['amount'],
                $data['from'] ?? null,
                $data['to'] ?? null,
                $data['catatan'] ?? null
            );
        } catch (Throwable $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->back()
            ->with('success', 'Pencairan fee dokter berhasil diposting. Referensi: '.$result['ref_id']);
    }

    public function bukuBesar(Request $request): View
    {
        $filters = $this->buildFilters($request);
        $coas = $this->fetchCoas();
        $selectedCoa = null;
        $normalBalance = 'D';
        if ($filters['kode_akun']) {
            $selectedCoa = Coa::with('header')->whereKey($filters['kode_akun'])->first();
            $normalBalance = $selectedCoa?->normalBalance() ?? 'D';
        }

        $entries = collect();
        $runningBalances = [];

        if ($filters['kode_akun']) {
            $baseQuery = JurnalEntry::with('coa')->where('kode_akun', $filters['kode_akun']);

            if ($filters['from']) {
                $baseQuery->where('tgl_jurnal', '>=', Carbon::parse($filters['from'])->toDateString());
            }
            if ($filters['to']) {
                $baseQuery->where('tgl_jurnal', '<=', Carbon::parse($filters['to'])->toDateString());
            }

            $trxIds = [];
            $paymentIds = [];

            if ($filters['q']) {
                $keyword = $filters['q'];
                $trxQuery = TransaksiPenjualan::query()
                    ->where('no_transaksi', 'like', "%{$keyword}%")
                    ->orWhere('id_transaksi', 'like', "%{$keyword}%");

                if ($invoiceColumn = TransaksiPenjualan::invoiceColumn()) {
                    $trxQuery->orWhere($invoiceColumn, 'like', "%{$keyword}%");
                }

                $trxIds = $trxQuery->pluck('id_transaksi')->all();

                $paymentIds = Pembayaran::query()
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

            if ($entries->count() > 0) {
                $first = $entries->first();
                $prior = JurnalEntry::where('kode_akun', $filters['kode_akun'])
                    ->where(function ($query) use ($filters) {
                        if ($filters['from']) {
                            $query->where('tgl_jurnal', '>=', Carbon::parse($filters['from'])->toDateString());
                        }
                        if ($filters['to']) {
                            $query->where('tgl_jurnal', '<=', Carbon::parse($filters['to'])->toDateString());
                        }
                    })
                    ->where(function ($query) use ($first) {
                        $query->where('tgl_jurnal', '<', $first->tgl_jurnal)
                            ->orWhere(function ($sub) use ($first) {
                                $sub->where('tgl_jurnal', $first->tgl_jurnal)
                                    ->where('id', '<', $first->id);
                            });
                    })
                    ->get();

                $priorNet = $this->sumNet($prior, $normalBalance);
                $running = $priorNet;

                foreach ($entries as $entry) {
                    $running += $this->runningDelta($entry, $normalBalance);
                    $runningBalances[$entry->id] = $running;
                }
            }
        }

        return view('kasir.laporan.buku-besar', [
            'entries' => $entries,
            'runningBalances' => $runningBalances,
            'filters' => $filters,
            'coas' => $coas,
            'selectedCoa' => $selectedCoa,
            'normalBalance' => $normalBalance,
        ]);
    }

    protected function buildFilters(Request $request): array
    {
        $from = $this->parseDate($request->query('from'));
        $to = $this->parseDate($request->query('to'));

        $refType = $request->query('ref_type');
        if (! in_array($refType, ['revenue', 'payment'], true)) {
            $refType = null;
        }

        return [
            'q' => trim((string) $request->query('q', '')) ?: null,
            'from' => $from,
            'to' => $to,
            'kode_akun' => $request->query('kode_akun') ?: null,
            'ref_type' => $refType,
        ];
    }

    protected function parseDate(?string $value): ?string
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

    protected function fetchCoas()
    {
        $query = Coa::query()->orderBy('kode_akun');

        if (Schema::hasColumn('coas', 'status')) {
            // Status nonaktif tidak ditampilkan untuk pemilihan akun baru.
            $query->where('status', 'aktif');
        }

        if (Schema::hasColumn('coas', 'is_active')) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    protected function buildReferenceMap(array $pairs): array
    {
        $trxIds = [];
        $paymentIds = [];

        foreach ($pairs as $pair) {
            if ($pair['ref_type'] === 'revenue') {
                $trxIds[] = $pair['ref_id'];
            }
            if ($pair['ref_type'] === 'payment') {
                $paymentIds[] = $pair['ref_id'];
            }
        }

        $trxMap = TransaksiPenjualan::whereIn('id_transaksi', $trxIds)->get()->keyBy('id_transaksi');
        $paymentMap = Pembayaran::with('transaksiPenjualan')
            ->whereIn('id_pembayaran', $paymentIds)
            ->get()
            ->keyBy('id_pembayaran');

        $references = [];

        foreach ($pairs as $pair) {
            $key = "{$pair['ref_type']}|{$pair['ref_id']}";
            $references[$key] = [
                'trx_no' => null,
                'invoice_no' => null,
                'order_id' => null,
                'gateway_transaction_id' => null,
            ];

            if ($pair['ref_type'] === 'revenue') {
                $trx = $trxMap->get($pair['ref_id']);
                if ($trx) {
                    $references[$key]['trx_no'] = $trx->no_transaksi ?? $trx->id_transaksi;
                    $references[$key]['invoice_no'] = $trx->invoiceNumber();
                }
            }

            if ($pair['ref_type'] === 'payment') {
                $payment = $paymentMap->get($pair['ref_id']);
                if ($payment) {
                    $references[$key]['order_id'] = $payment->order_id;
                    $references[$key]['gateway_transaction_id'] = $payment->gateway_transaction_id;
                    $trx = $payment->transaksiPenjualan;
                    if ($trx) {
                        $references[$key]['trx_no'] = $trx->no_transaksi ?? $trx->id_transaksi;
                        $references[$key]['invoice_no'] = $trx->invoiceNumber();
                    }
                }
            }
        }

        return $references;
    }

    protected function buildJurnalUmumPayload(array $filters, bool $paginate): array
    {
        $baseQuery = JurnalEntry::query();

        if ($filters['from']) {
            $baseQuery->where('tgl_jurnal', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if ($filters['to']) {
            $baseQuery->where('tgl_jurnal', '<=', Carbon::parse($filters['to'])->toDateString());
        }
        if ($filters['kode_akun']) {
            $baseQuery->where('kode_akun', $filters['kode_akun']);
        }
        if ($filters['ref_type']) {
            $baseQuery->where('ref_type', $filters['ref_type']);
        }

        $trxIds = [];
        $paymentIds = [];

        if ($filters['q']) {
            $keyword = $filters['q'];
            $trxQuery = TransaksiPenjualan::query()
                ->where('no_transaksi', 'like', "%{$keyword}%")
                ->orWhere('id_transaksi', 'like', "%{$keyword}%");

            if ($invoiceColumn = TransaksiPenjualan::invoiceColumn()) {
                $trxQuery->orWhere($invoiceColumn, 'like', "%{$keyword}%");
            }

            $trxIds = $trxQuery->pluck('id_transaksi')->all();

            $paymentIds = Pembayaran::query()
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

        $groupQuery = (clone $baseQuery)
            ->select('ref_type', 'ref_id', DB::raw('MAX(tgl_jurnal) as last_date'), DB::raw('MAX(id) as last_id'))
            ->groupBy('ref_type', 'ref_id')
            ->orderByDesc('last_date')
            ->orderByDesc('last_id');

        $groups = $paginate
            ? $groupQuery->paginate(25)->withQueryString()
            : $groupQuery->get();

        $pairs = $groups->map(fn ($row) => ['ref_type' => $row->ref_type, 'ref_id' => $row->ref_id])->all();

        $entries = collect();
        if ($pairs !== []) {
            $entries = (clone $baseQuery)
                ->with('coa')
                ->where(function ($query) use ($pairs) {
                    foreach ($pairs as $pair) {
                        $query->orWhere(function ($sub) use ($pair) {
                            $sub->where('ref_type', $pair['ref_type'])
                                ->where('ref_id', $pair['ref_id']);
                        });
                    }
                })
                ->orderBy('tgl_jurnal')
                ->orderBy('id')
                ->get();
        }

        $entriesByGroup = $entries
            ->groupBy(fn ($entry) => "{$entry->ref_type}|{$entry->ref_id}")
            ->map(function ($groupEntries) {
                $entriesWithAmounts = $groupEntries->map(function ($entry) {
                    $debit = $entry->posisi_dr_cr === 'D' ? (float) $entry->nominal : 0;
                    $credit = $entry->posisi_dr_cr === 'K' ? (float) $entry->nominal : 0;
                    $entry->setAttribute('debit', $debit);
                    $entry->setAttribute('kredit', $credit);

                    return $entry;
                })->values();

                $debits = $entriesWithAmounts->filter(fn ($entry) => (float) $entry->debit > 0);
                $credits = $entriesWithAmounts->filter(fn ($entry) => (float) $entry->kredit > 0);

                return $debits->concat($credits)->values();
            });
        $references = $this->buildReferenceMap($pairs);
        $groupDisplays = $this->buildJurnalUmumDisplays($groups, $references);

        $groupTotals = [];
        foreach ($entriesByGroup as $key => $groupEntries) {
            $debit = $groupEntries->where('posisi_dr_cr', 'D')->sum('nominal');
            $credit = $groupEntries->where('posisi_dr_cr', 'K')->sum('nominal');
            $groupTotals[$key] = [
                'debit' => $debit,
                'credit' => $credit,
                'balanced' => $debit === $credit,
            ];
        }

        return [
            'groups' => $groups,
            'entriesByGroup' => $entriesByGroup,
            'groupTotals' => $groupTotals,
            'references' => $references,
            'groupDisplays' => $groupDisplays,
        ];
    }

    protected function buildJurnalUmumDisplays($groups, array $references): array
    {
        $typeLabels = [
            'revenue' => 'Pengakuan Pendapatan',
            'payment' => 'Pembayaran',
        ];

        $displays = [];
        foreach ($groups as $group) {
            $key = "{$group->ref_type}|{$group->ref_id}";
            $reference = $references[$key] ?? [];
            $displayRef = $this->resolveDisplayRef(
                $reference['invoice_no'] ?? null,
                $reference['order_id'] ?? null,
                $reference['trx_no'] ?? null,
                $group->ref_id
            );

            $displays[$key] = [
                'display_ref' => $displayRef,
                'system_id' => "{$group->ref_type} · {$group->ref_id}",
                'jenis_label' => $typeLabels[$group->ref_type] ?? 'Penyesuaian',
                'tanggal_jurnal' => $group->last_date,
                'tanggal_fmt' => Carbon::parse($group->last_date)->format('d/m/Y'),
            ];
        }

        return $displays;
    }

    protected function resolveDisplayRef(?string $invoiceNo, ?string $orderId, ?string $trxNo, string $fallbackId): string
    {
        if ($invoiceNo) {
            return $this->formatShortCode('INV', $invoiceNo);
        }
        if ($orderId) {
            return $this->formatShortCode('ORD', $orderId);
        }
        if ($trxNo) {
            return $this->formatShortCode('TRX', $trxNo);
        }
        return 'TRX-000000';
    }

    protected function formatShortCode(string $prefix, string $value): string
    {
        $digits = preg_replace('/\\D+/', '', $value);
        if ($digits !== '') {
            $tail = substr($digits, -6);
            return $prefix.'-'.str_pad($tail, 6, '0', STR_PAD_LEFT);
        }

        return $prefix.'-000000';
    }

    protected function sumNet($entries, string $normalBalance): int
    {
        $running = 0;
        foreach ($entries as $entry) {
            $running += $this->runningDelta($entry, $normalBalance);
        }

        return $running;
    }

    protected function runningDelta(JurnalEntry $entry, string $normalBalance): int
    {
        $debit = $entry->posisi_dr_cr === 'D' ? (int) $entry->nominal : 0;
        $credit = $entry->posisi_dr_cr === 'K' ? (int) $entry->nominal : 0;

        if ($normalBalance === 'K') {
            return $credit - $debit;
        }

        return $debit - $credit;
    }

    protected function buildReportFilters(Request $request): array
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

    protected function resolveCoaByName(string $name): string
    {
        static $cache = [];

        if (isset($cache[$name])) {
            return $cache[$name];
        }

        $found = Coa::where('nama_akun', $name)->firstOrFail();
        $cache[$name] = $found->kode_akun;

        return $found->kode_akun;
    }

    protected function buildJasaDokterQuery(array $filters): \Illuminate\Database\Eloquent\Builder
    {
        $query = TransaksiPenjualan::query()
            ->whereNotNull('id_dokter')
            ->with([
                'dokter.user',
            ]);

        if ($filters['from']) {
            $query->where('tgl_transaksi', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if ($filters['to']) {
            $query->where('tgl_transaksi', '<=', Carbon::parse($filters['to'])->toDateString());
        }
        if ($filters['q']) {
            $keyword = $filters['q'];
            $query->where(function ($sub) use ($keyword) {
                $sub->where('no_transaksi', 'like', "%{$keyword}%")
                    ->orWhere('id_transaksi', 'like', "%{$keyword}%")
                    ->orWhereHas('dokter.user', function ($user) use ($keyword) {
                        $user->where('name', 'like', "%{$keyword}%");
                    });
            });
        }

        return $query->orderByDesc('tgl_transaksi')->orderByDesc('created_at');
    }

    protected function buildJasaDokterRevenueMaps(Collection $transactions): array
    {
        $utangCode = $this->resolveCoaByName('Utang Jasa Dokter');
        $apotekCode = $this->resolveCoaByName('Pendapatan Jasa Dokter');

        $trxIds = $transactions->pluck('id_transaksi')->all();

        $revenueEntries = $trxIds === []
            ? collect()
            : JurnalEntry::query()
                ->select('ref_id', 'kode_akun', DB::raw('SUM(nominal) as total'))
                ->where('ref_type', 'revenue')
                ->whereIn('ref_id', $trxIds)
                ->whereIn('kode_akun', [$utangCode, $apotekCode])
                ->where('posisi_dr_cr', 'K')
                ->groupBy('ref_id', 'kode_akun')
                ->get();

        $utangMap = $revenueEntries
            ->where('kode_akun', $utangCode)
            ->keyBy('ref_id')
            ->map(fn ($row) => (int) $row->total)
            ->all();
        $grossMap = $revenueEntries
            ->where('kode_akun', $apotekCode)
            ->keyBy('ref_id')
            ->map(fn ($row) => (int) $row->total)
            ->all();

        return [$utangMap, $grossMap];
    }

    protected function buildDoctorFeeSettlementPaidMap(array $filters, string $utangCode): array
    {
        $query = JurnalEntry::query()
            ->select('assignment', DB::raw('SUM(nominal) as total'))
            ->where('ref_type', 'doctor_fee_settlement')
            ->where('kode_akun', $utangCode)
            ->where('posisi_dr_cr', 'D')
            ->groupBy('assignment');

        if ($filters['from']) {
            $query->where('tgl_jurnal', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if ($filters['to']) {
            $query->where('tgl_jurnal', '<=', Carbon::parse($filters['to'])->toDateString());
        }

        $entries = $query->get();
        $map = [];

        foreach ($entries as $entry) {
            $doctorId = $this->extractDoctorIdFromAssignment($entry->assignment);
            if ($doctorId === null) {
                continue;
            }
            $map[$doctorId] = ($map[$doctorId] ?? 0) + (int) $entry->total;
        }

        return $map;
    }

    protected function extractDoctorIdFromAssignment(?string $assignment): ?string
    {
        if (! $assignment) {
            return null;
        }
        $prefix = 'doctor_id:';
        if (str_starts_with($assignment, $prefix)) {
            $doctorId = substr($assignment, strlen($prefix));

            return $doctorId !== '' ? $doctorId : null;
        }

        return null;
    }

    protected function buildJasaDokterReportRows(Collection $transactions, array $filters, array $utangMap, array $grossMap): Collection
    {
        $transactions->loadMissing(['dokter.user']);

        $utangCode = $this->resolveCoaByName('Utang Jasa Dokter');
        $trxIds = $transactions->pluck('id_transaksi')->all();

        $paidEntries = $trxIds === []
            ? collect()
            : JurnalEntry::query()
                ->select('ref_id', DB::raw('SUM(nominal) as total'))
                ->where('ref_type', 'doctor_fee')
                ->whereIn('ref_id', $trxIds)
                ->where('kode_akun', $utangCode)
                ->where('posisi_dr_cr', 'D')
                ->when($filters['from'], function ($query) use ($filters) {
                    $query->where('tgl_jurnal', '>=', Carbon::parse($filters['from'])->toDateString());
                })
                ->when($filters['to'], function ($query) use ($filters) {
                    $query->where('tgl_jurnal', '<=', Carbon::parse($filters['to'])->toDateString());
                })
                ->groupBy('ref_id')
                ->get();

        $paidMap = $paidEntries->keyBy('ref_id')->map(fn ($row) => (int) $row->total);
        $settlementPaidMap = $this->buildDoctorFeeSettlementPaidMap($filters, $utangCode);

        $rows = $transactions
            ->groupBy('id_dokter')
            ->map(function ($items, $doctorId) use ($utangMap, $grossMap, $paidMap, $settlementPaidMap) {
                $first = $items->first();
                $doctorFee = $items->sum(fn ($trx) => $utangMap[$trx->id_transaksi] ?? 0);
                $totalReceipts = $items->sum(fn ($trx) => $grossMap[$trx->id_transaksi] ?? 0);
                $pharmacyFee = max($totalReceipts - $doctorFee, 0);
                $paidTotal = $items->sum(fn ($trx) => $paidMap[$trx->id_transaksi] ?? 0);
                $paidTotal += (int) ($settlementPaidMap[$doctorId] ?? 0);
                $outstanding = max($doctorFee - $paidTotal, 0);
                $patientCount = $items->count();

                return (object) [
                    'dokter_id' => $doctorId,
                    'dokter' => $first->dokter,
                    'jumlah_transaksi' => $patientCount,
                    'tarif_konsultasi' => $patientCount > 0 ? (int) round($totalReceipts / $patientCount) : 0,
                    'total_jasa' => $totalReceipts,
                    'bagian_dokter' => $doctorFee,
                    'bagian_apotek' => $pharmacyFee,
                    'persentase_dokter' => $totalReceipts > 0 ? (float) round(($doctorFee / $totalReceipts) * 100, 2) : 0.0,
                    'total_terbayar' => $paidTotal,
                    'status_pembayaran_jasa' => $outstanding <= 0 ? 'Tercairkan' : 'Belum Dicairkan',
                    'sisa_bayar' => $outstanding,
                ];
            })
            ->sortBy(function ($row) {
                return $row->dokter?->user?->name ?? '';
            })
            ->values();

        return $rows;
    }

    protected function resolveJasaDokterAnchorDate(array $filters, Collection $transactions): ?Carbon
    {
        $from = $filters['from'] ? Carbon::parse($filters['from']) : null;
        $to = $filters['to'] ? Carbon::parse($filters['to']) : null;

        if ($from && $to && $from->isSameDay($to)) {
            return $from->startOfDay();
        }

        if ($transactions->isEmpty()) {
            return null;
        }

        $max = $transactions
            ->map(fn ($trx) => $trx->tgl_transaksi ? Carbon::parse($trx->tgl_transaksi)->startOfDay() : null)
            ->filter()
            ->max();

        return $max ? Carbon::parse($max)->startOfDay() : null;
    }

    protected function buildJasaDokterDailySummary(array $filters, Collection $transactions, array $utangMap): array
    {
        $anchor = $this->resolveJasaDokterAnchorDate($filters, $transactions);
        if (! $anchor) {
            return ['Total Fee Dokter per Hari', 0];
        }

        $dailyTotal = $transactions->filter(function ($trx) use ($anchor) {
            return $trx->tgl_transaksi && Carbon::parse($trx->tgl_transaksi)->isSameDay($anchor);
        })->sum(function ($trx) use ($utangMap) {
            return $utangMap[$trx->id_transaksi] ?? 0;
        });

        return ['Total Fee Dokter per Hari', (int) $dailyTotal];
    }

    protected function buildJasaDokterMonthSummary(array $filters, Collection $transactions, array $utangMap): array
    {
        $from = $filters['from'] ? Carbon::parse($filters['from']) : null;
        $to = $filters['to'] ? Carbon::parse($filters['to']) : null;

        if ($from && $to && ! $from->isSameMonth($to)) {
            $periodTotal = $transactions->sum(function ($trx) use ($utangMap) {
                return $utangMap[$trx->id_transaksi] ?? 0;
            });

            return ['Total Fee Dokter Periode', (int) $periodTotal];
        }

        $anchor = $this->resolveJasaDokterAnchorDate($filters, $transactions);
        if (! $anchor) {
            return ['Total Fee Dokter Bulan', 0];
        }

        $monthTotal = $transactions->filter(function ($trx) use ($anchor) {
            return $trx->tgl_transaksi && Carbon::parse($trx->tgl_transaksi)->isSameMonth($anchor);
        })->sum(function ($trx) use ($utangMap) {
            return $utangMap[$trx->id_transaksi] ?? 0;
        });

        $label = 'Total Fee Dokter Bulan '.$anchor->translatedFormat('F Y');

        return [$label, (int) $monthTotal];
    }

    protected function paginateJasaDokterRows(Collection $rows, Request $request): LengthAwarePaginator
    {
        $perPage = 25;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $paged = $rows->forPage($page, $perPage)->values();

        return new LengthAwarePaginator(
            $paged,
            $rows->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );
    }
}
