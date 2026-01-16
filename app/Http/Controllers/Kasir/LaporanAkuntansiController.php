<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Coa;
use App\Models\CoaOpeningBalance;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use App\Services\GenerateJurnalService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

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

        $query->orderByDesc('tgl_transaksi')->orderByDesc('created_at');
        $transactions = $query->paginate(25)->withQueryString();

        $utangCode = $this->resolveCoaByName('Utang Jasa Dokter');
        $apotekCode = $this->resolveCoaByName('Pendapatan Jasa Dokter (Bagian Apotek)');

        $trxIds = $transactions->pluck('id_transaksi')->all();

        $revenueEntries = $trxIds === []
            ? collect()
            : JurnalEntry::query()
                ->select('ref_id', 'kode_akun', DB::raw('SUM(nominal) as total'))
                ->where('ref_type', 'revenue')
                ->whereIn('ref_id', $trxIds)
                ->whereIn('kode_akun', [$utangCode, $apotekCode])
                ->groupBy('ref_id', 'kode_akun')
                ->get();

        $paidEntries = $trxIds === []
            ? collect()
            : JurnalEntry::query()
                ->select('ref_id', DB::raw('SUM(nominal) as total'))
                ->where('ref_type', 'doctor_fee')
                ->whereIn('ref_id', $trxIds)
                ->where('kode_akun', $utangCode)
                ->where('posisi_dr_cr', 'D')
                ->groupBy('ref_id')
                ->get();

        $utangMap = $revenueEntries
            ->where('kode_akun', $utangCode)
            ->keyBy('ref_id')
            ->map(fn ($row) => (int) $row->total);
        $apotekMap = $revenueEntries
            ->where('kode_akun', $apotekCode)
            ->keyBy('ref_id')
            ->map(fn ($row) => (int) $row->total);
        $paidMap = $paidEntries->keyBy('ref_id')->map(fn ($row) => (int) $row->total);

        $transactions->getCollection()->transform(function ($trx) use ($utangMap, $apotekMap, $paidMap) {
            $bagianDokter = $utangMap[$trx->id_transaksi] ?? 0;
            $bagianApotek = $apotekMap[$trx->id_transaksi] ?? 0;
            $paid = $paidMap[$trx->id_transaksi] ?? 0;
            $trx->total_jasa = $bagianDokter + $bagianApotek;
            $trx->bagian_dokter = $bagianDokter;
            $trx->bagian_apotek = $bagianApotek;
            $trx->status_pembayaran_jasa = $bagianDokter > 0 && $paid >= $bagianDokter ? 'Sudah Dibayar' : 'Belum Dibayar';
            $trx->jumlah_transaksi = 1;
            $trx->sisa_bayar = max($bagianDokter - $paid, 0);

            return $trx;
        });

        return view('kasir.laporan.jasa-dokter', [
            'transactions' => $transactions,
            'filters' => $filters,
        ]);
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

    public function bukuBesar(Request $request): View
    {
        $filters = $this->buildFilters($request);
        $coas = $this->fetchCoas();

        $entries = collect();
        $openingBalance = 0;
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

            $openingBalance = $this->computeOpeningBalance($filters);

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

                $priorNet = $this->sumNet($prior);
                $running = $openingBalance + $priorNet;

                foreach ($entries as $entry) {
                    $delta = $entry->posisi_dr_cr === 'D' ? $entry->nominal : -$entry->nominal;
                    $running += $delta;
                    $runningBalances[$entry->id] = $running;
                }
            }
        }

        return view('kasir.laporan.buku-besar', [
            'entries' => $entries,
            'openingBalance' => $openingBalance,
            'runningBalances' => $runningBalances,
            'filters' => $filters,
            'coas' => $coas,
        ]);
    }

    private function buildFilters(Request $request): array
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

    private function fetchCoas()
    {
        $query = Coa::query()->orderBy('kode_akun');

        if (Schema::hasColumn('coas', 'is_active')) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    private function buildReferenceMap(array $pairs): array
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

    private function buildJurnalUmumPayload(array $filters, bool $paginate): array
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

    private function buildJurnalUmumDisplays($groups, array $references): array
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

    private function resolveDisplayRef(?string $invoiceNo, ?string $orderId, ?string $trxNo, string $fallbackId): string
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

    private function formatShortCode(string $prefix, string $value): string
    {
        $digits = preg_replace('/\\D+/', '', $value);
        if ($digits !== '') {
            $tail = substr($digits, -6);
            return $prefix.'-'.str_pad($tail, 6, '0', STR_PAD_LEFT);
        }

        return $prefix.'-000000';
    }

    private function computeOpeningBalance(array $filters): int
    {
        if (! $filters['from'] || ! $filters['kode_akun']) {
            return 0;
        }

        $fromDate = Carbon::parse($filters['from'])->toDateString();

        if (! Schema::hasTable('coa_opening_balances')) {
            $entries = JurnalEntry::where('kode_akun', $filters['kode_akun'])
                ->where('tgl_jurnal', '<', $fromDate)
                ->get();

            return $this->sumNet($entries);
        }

        $opening = CoaOpeningBalance::where('kode_akun', $filters['kode_akun'])
            ->where('as_of_date', '<=', $fromDate)
            ->orderByDesc('as_of_date')
            ->first();

        if (! $opening) {
            $entries = JurnalEntry::where('kode_akun', $filters['kode_akun'])
                ->where('tgl_jurnal', '<', $fromDate)
                ->get();

            return $this->sumNet($entries);
        }

        $carryEntries = JurnalEntry::where('kode_akun', $filters['kode_akun'])
            ->where('tgl_jurnal', '>', $opening->as_of_date)
            ->where('tgl_jurnal', '<', $fromDate)
            ->get();

        return (int) $opening->amount + $this->sumNet($carryEntries);
    }

    private function sumNet($entries): int
    {
        $running = 0;
        foreach ($entries as $entry) {
            $running += $entry->posisi_dr_cr === 'D' ? $entry->nominal : -$entry->nominal;
        }

        return $running;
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

    private function resolveCoaByName(string $name): string
    {
        static $cache = [];

        if (isset($cache[$name])) {
            return $cache[$name];
        }

        $found = Coa::where('nama_akun', $name)->firstOrFail();
        $cache[$name] = $found->kode_akun;

        return $found->kode_akun;
    }
}
