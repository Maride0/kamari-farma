<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Coa;
use App\Models\Dokter;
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
        $rows = $this->buildCurrentDoctorHonorRows($filters);
        $transactions = $this->paginateJasaDokterRows($rows, $request);
        $total = (int) $rows->sum('honor_timbul');

        return view('kasir.laporan.jasa-dokter', [
            'transactions' => $transactions,
            'filters' => $filters,
            'dailyLabel' => 'Honor Timbul Periode',
            'dailyTotal' => $total,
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
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'source' => ['required', 'in:cash,bank'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = app(DoctorFeeSettlementService::class)->settle(
                $data['doctor_id'],
                $data['year'],
                $data['month'],
                $data['source'],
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
        $ledgerReferences = [];

        if ($filters['kode_akun']) {
            $baseQuery = JurnalEntry::with('coa')->where('kode_akun', $filters['kode_akun']);

            if ($filters['from']) {
                $baseQuery->where('tgl_jurnal', '>=', Carbon::parse($filters['from'])->toDateString());
            }
            if ($filters['to']) {
                $baseQuery->where('tgl_jurnal', '<=', Carbon::parse($filters['to'])->toDateString());
            }

            $baseQuery = $this->applyLedgerSearch($baseQuery, $filters['q']);

            $baseQuery->orderBy('tgl_jurnal')
                ->orderBy('id');

            $filteredQuery = clone $baseQuery;
            $entries = $baseQuery->paginate(50)->withQueryString();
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
            'ledgerReferences' => $ledgerReferences,
        ]);
    }

    protected function applyLedgerSearch($query, ?string $keyword)
    {
        if (! $keyword) {
            return $query;
        }

        $like = "%{$keyword}%";
        $trxQuery = TransaksiPenjualan::query()->where(function ($nested) use ($like) {
            $nested->where('no_transaksi', 'like', $like)
                ->orWhere('id_transaksi', 'like', $like)
                ->orWhereHas('pasien', fn ($patient) => $patient->where('nama_pasien', 'like', $like))
                ->orWhereHas('dokter.user', fn ($user) => $user->where('name', 'like', $like));
        });
        if ($invoiceColumn = TransaksiPenjualan::invoiceColumn()) {
            $trxQuery->orWhere($invoiceColumn, 'like', $like);
        }
        $trxIds = $trxQuery->pluck('id_transaksi')->all();

        $doctorIds = Dokter::query()
            ->where('id_dokter', 'like', $like)
            ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like))
            ->pluck('id_dokter')
            ->all();
        $settlementIds = $doctorIds === [] ? [] : JurnalEntry::query()
            ->where('ref_type', 'doctor_fee_settlement')
            ->where(function ($nested) use ($doctorIds) {
                foreach ($doctorIds as $doctorId) {
                    $nested->orWhere('assignment', 'like', '%doctor_id:'.$doctorId.'|%');
                }
            })
            ->pluck('ref_id')
            ->all();

        $paymentQuery = Pembayaran::query()->where(function ($nested) use ($like, $trxIds) {
            $nested->where('order_id', 'like', $like)
                ->orWhere('gateway_transaction_id', 'like', $like);
            if ($trxIds !== []) {
                $nested->orWhereIn('id_transaksi', $trxIds);
            }
        });
        $paymentIds = $paymentQuery->pluck('id_pembayaran')->all();

        return $query->where(function ($nested) use ($like, $trxIds, $paymentIds, $settlementIds) {
            $nested->where('ref_id', 'like', $like)
                ->orWhere('assignment', 'like', $like)
                ->orWhere('keterangan', 'like', $like);
            if ($trxIds !== []) {
                $nested->orWhere(function ($sub) use ($trxIds) {
                    $sub->whereIn('ref_type', ['revenue', 'doctor_fee'])
                        ->whereIn('ref_id', $trxIds);
                });
            }
            if ($paymentIds !== []) {
                $nested->orWhere(function ($sub) use ($paymentIds) {
                    $sub->whereIn('ref_type', ['payment', 'qris_payout'])
                        ->whereIn('ref_id', $paymentIds);
                });
            }
            if ($settlementIds !== []) {
                $nested->orWhere(function ($sub) use ($settlementIds) {
                    $sub->where('ref_type', 'doctor_fee_settlement')
                        ->whereIn('ref_id', $settlementIds);
                });
            }
        });
    }

    protected function buildLedgerReferences($entries): array
    {
        $rows = method_exists($entries, 'items') ? collect($entries->items()) : collect($entries);
        $pairs = $rows->map(fn ($entry) => [
            'ref_type' => $entry->ref_type,
            'ref_id' => $entry->ref_id,
        ])->unique(fn ($pair) => $pair['ref_type'].'|'.$pair['ref_id'])->values()->all();
        $references = $this->buildReferenceMap($pairs);
        $result = [];

        foreach ($rows as $entry) {
            $key = $entry->ref_type.'|'.$entry->ref_id;
            $reference = $references[$key] ?? [];
            $label = match ($entry->ref_type) {
                'payment' => $entry->kode_akun === '212'
                    ? 'Utang Jasa Dokter'
                    : ($entry->coa?->nama_akun ?? 'Penjualan'),
                'qris_payout' => 'Pencairan QRIS ke Bank',
                'doctor_fee_settlement' => 'Pembayaran Honor Dokter',
                'revenue' => 'Penjualan (Legacy)',
                'doctor_fee' => 'Pembayaran Honor Dokter (Legacy)',
                default => $entry->keterangan ?: 'Penyesuaian',
            };

            if ($entry->ref_type === 'doctor_fee_settlement') {
                $period = $reference['honor_period'] ?? null;
                $doctor = $reference['doctor_name'] ?? null;
                $doctorId = $reference['doctor_id'] ?? null;
                $secondary = trim(($period ? Carbon::createFromFormat('Y-m', $period)->format('F Y').' · ' : '')
                    .($doctor ?: 'Dokter')
                    .($doctorId ? ' ('.$doctorId.')' : ''));
            } else {
                $secondary = $reference['trx_no'] ?? null;
                if ($secondary && ! empty($reference['doctor_name'])) {
                    $secondary .= ' · '.$reference['doctor_name'];
                    if (! empty($reference['doctor_id'])) {
                        $secondary .= ' ('.$reference['doctor_id'].')';
                    }
                }
            }

            $result[$entry->id] = ['label' => $label, 'reference' => $secondary ?: null];
        }

        return $result;
    }

    protected function buildFilters(Request $request): array
    {
        $from = $this->parseDate($request->query('from'));
        $to = $this->parseDate($request->query('to'));

        $refType = $request->query('ref_type');
        if (! in_array($refType, ['sales', 'qris_payout', 'revenue', 'payment', 'doctor_fee_settlement', 'doctor_fee'], true)) {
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
        $settlementIds = [];

        foreach ($pairs as $pair) {
            if ($pair['ref_type'] === 'revenue') {
                $trxIds[] = $pair['ref_id'];
            }
            if ($pair['ref_type'] === 'payment') {
                $paymentIds[] = $pair['ref_id'];
            }
            if ($pair['ref_type'] === 'qris_payout') {
                $paymentIds[] = $pair['ref_id'];
            }
            if ($pair['ref_type'] === 'doctor_fee') {
                $trxIds[] = $pair['ref_id'];
            }
            if ($pair['ref_type'] === 'doctor_fee_settlement') {
                $settlementIds[] = $pair['ref_id'];
            }
        }

        $trxMap = TransaksiPenjualan::with(['pasien', 'dokter.user', 'rme', 'eResep'])
            ->whereIn('id_transaksi', array_unique($trxIds))
            ->get()
            ->keyBy('id_transaksi');
        $paymentMap = Pembayaran::with([
            'transaksiPenjualan.pasien',
            'transaksiPenjualan.dokter.user',
            'transaksiPenjualan.rme',
            'transaksiPenjualan.eResep',
            'transaksiPenjualan.detailTransaksis.item',
        ])
            ->whereIn('id_pembayaran', array_unique($paymentIds))
            ->get()
            ->keyBy('id_pembayaran');
        $settlementEntries = JurnalEntry::with('coa')
            ->where('ref_type', 'doctor_fee_settlement')
            ->whereIn('ref_id', $settlementIds)
            ->get()
            ->groupBy('ref_id');

        $settlementDoctorIds = $settlementEntries
            ->flatten(1)
            ->pluck('assignment')
            ->map(fn ($assignment) => preg_match('/(?:^|\|)doctor_id:([^|]+)/', (string) $assignment, $match) ? $match[1] : null)
            ->filter()
            ->unique()
            ->values();
        $settlementDoctors = Dokter::with('user')
            ->whereIn('id_dokter', $settlementDoctorIds)
            ->get()
            ->keyBy('id_dokter');

        $references = [];

        foreach ($pairs as $pair) {
            $key = "{$pair['ref_type']}|{$pair['ref_id']}";
            $references[$key] = [
                'trx_no' => null,
                'invoice_no' => null,
                'patient_name' => null,
                'patient_id' => null,
                'doctor_name' => null,
                'doctor_id' => null,
                'transaction_date' => null,
                'payment_date' => null,
                'payment_method' => null,
                'payment_status' => null,
                'rme_id' => null,
                'eresep_id' => null,
                'payment_id' => null,
                'order_id' => null,
                'gateway_transaction_id' => null,
                'legacy' => false,
                'honor_period' => null,
                'settlement_asset_code' => null,
                'settlement_asset_name' => null,
                'settlement_amount' => null,
            ];

            if (in_array($pair['ref_type'], ['revenue', 'doctor_fee'], true)) {
                $trx = $trxMap->get($pair['ref_id']);
                if ($trx) {
                    $references[$key] = array_merge($references[$key], $this->transactionReference($trx));
                }
                $references[$key]['legacy'] = true;
            }

            if (in_array($pair['ref_type'], ['payment', 'qris_payout'], true)) {
                $payment = $paymentMap->get($pair['ref_id']);
                if ($payment) {
                    $references[$key]['payment_id'] = $payment->id_pembayaran;
                    $references[$key]['order_id'] = $payment->order_id;
                    $references[$key]['gateway_transaction_id'] = $payment->gateway_transaction_id;
                    $references[$key]['payment_date'] = $payment->tgl_pembayaran;
                    $references[$key]['payment_method'] = $payment->metode_pembayaran;
                    $references[$key]['payment_status'] = $payment->status_pembayaran;
                    $trx = $payment->transaksiPenjualan;
                    if ($trx) {
                        $references[$key] = array_merge($references[$key], $this->transactionReference($trx));
                        if ($pair['ref_type'] === 'payment') {
                            $references[$key]['discount'] = $this->discountReference($trx);
                        }
                    }
                }
            }

            if ($pair['ref_type'] === 'doctor_fee_settlement') {
                $entries = $settlementEntries->get($pair['ref_id'], collect());
                $assignment = (string) $entries->first()?->assignment;
                preg_match('/(?:^|\|)doctor_id:([^|]+)/', $assignment, $doctorMatch);
                preg_match('/(?:^|\|)period:(\d{4}-\d{2})/', $assignment, $periodMatch);
                $doctorId = $doctorMatch[1] ?? null;
                $doctor = $doctorId ? $settlementDoctors->get($doctorId) : null;
                $credit = $entries->firstWhere('posisi_dr_cr', 'K');
                $debit = $entries->firstWhere('posisi_dr_cr', 'D');
                $references[$key]['doctor_id'] = $doctorId;
                $references[$key]['doctor_name'] = $doctor?->user?->name;
                $references[$key]['honor_period'] = $periodMatch[1] ?? null;
                $references[$key]['settlement_asset_code'] = $credit?->kode_akun;
                $references[$key]['settlement_asset_name'] = $credit?->coa?->nama_akun;
                $references[$key]['settlement_amount'] = $debit?->nominal;
            }
        }

        return $references;
    }

    protected function transactionReference(TransaksiPenjualan $trx): array
    {
        return [
            'trx_no' => $trx->no_transaksi ?? $trx->id_transaksi,
            'invoice_no' => $trx->invoiceNumber(),
            'patient_name' => $trx->pasien?->nama_pasien,
            'patient_id' => $trx->id_pasien,
            'doctor_name' => $trx->dokter?->user?->name,
            'doctor_id' => $trx->id_dokter,
            'transaction_date' => $trx->tgl_transaksi,
            'rme_id' => $trx->id_rme,
            'eresep_id' => $trx->id_eresep,
        ];
    }

    /**
     * Reuses the authoritative transaction total and the payment allocation
     * proportions for a concise, group-level journal explanation.
     */
    protected function discountReference(TransaksiPenjualan $trx): ?array
    {
        $totals = app(\App\Services\TransactionTotalService::class)->calculate($trx);
        $discountTotal = min(max((int) $totals['diskon'], 0), (int) $totals['subtotal']);
        if ($discountTotal <= 0) {
            return null;
        }

        $medicineGross = 0;
        $consultationGross = 0;
        $otherGross = [];
        foreach ($trx->detailTransaksis as $detail) {
            $gross = (int) ($detail->subtotal ?? ((int) $detail->qty * (int) $detail->harga_satuan));
            if ($gross <= 0) {
                continue;
            }
            if ($detail->item?->tipe_item === 'obat') {
                $medicineGross += $gross;
            } elseif ((string) $detail->id_item === 'JSA001') {
                $consultationGross += $gross;
            } else {
                $account = $detail->kode_akun_pendapatan ?: $detail->item?->kode_akun_pendapatan ?: 'other';
                $otherGross[$account] = ($otherGross[$account] ?? 0) + $gross;
            }
        }

        $totalGross = $medicineGross + $consultationGross + array_sum($otherGross);
        $medicine = $totalGross > 0 ? intdiv($discountTotal * $medicineGross, $totalGross) : 0;
        $consultation = $totalGross > 0 ? intdiv($discountTotal * $consultationGross, $totalGross) : 0;
        $other = $totalGross > 0 ? intdiv($discountTotal * array_sum($otherGross), $totalGross) : 0;
        $remainder = $discountTotal - $medicine - $consultation - $other;
        if ($remainder > 0) {
            if ($otherGross !== []) {
                $other += $remainder;
            } elseif ($consultationGross > 0) {
                $consultation += $remainder;
            } else {
                $medicine += $remainder;
            }
        }

        return [
            'percent' => (float) $totals['discount_percent'],
            'medicine' => $medicine,
            'consultation' => $consultation,
            'other' => $other,
        ];
    }

    protected function conciseDescription(JurnalEntry $entry): string
    {
        $description = trim((string) ($entry->keterangan ?: $entry->coa?->nama_akun ?: '-'));
        $description = preg_replace('/\s+\(diskon global .*\)$/u', '', $description) ?: $description;

        return str_starts_with($description, 'Potongan Penjualan')
            ? 'Potongan Penjualan'
            : $description;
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
        if ($filters['ref_type'] === 'sales') {
            $baseQuery->whereIn('ref_type', ['payment', 'revenue']);
        } elseif ($filters['ref_type'] === 'qris_payout') {
            $baseQuery->where('ref_type', 'qris_payout');
        } elseif ($filters['ref_type']) {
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
                        $sub->whereIn('ref_type', ['payment', 'qris_payout'])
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
                    $entry->setAttribute('display_keterangan', $this->conciseDescription($entry));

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
            'revenue' => 'Penjualan (Legacy)',
            'payment' => 'Penjualan',
            'qris_payout' => 'Pencairan QRIS ke Bank',
            'doctor_fee_settlement' => 'Pembayaran Honor Dokter',
            'doctor_fee' => 'Pembayaran Honor Dokter (Legacy)',
        ];

        $displays = [];
        foreach ($groups as $group) {
            $key = "{$group->ref_type}|{$group->ref_id}";
            $reference = $references[$key] ?? [];
            // Current payment and payout journals use the canonical sales
            // transaction number as their business-facing reference.
            $displayRef = in_array($group->ref_type, ['payment', 'qris_payout'], true)
                && ! empty($reference['trx_no'])
                ? $this->formatShortCode('TRX', $reference['trx_no'])
                : $this->resolveDisplayRef(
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
                'reference' => $reference,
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
        return $fallbackId;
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
        $year = (int) $request->query('year', now()->year);
        $month = (int) $request->query('month', now()->month);
        if ($year < 2000 || $year > 2100) $year = now()->year;
        if ($month < 1 || $month > 12) $month = now()->month;

        $method = $request->query('method');
        if (! in_array($method, ['cash', 'qris'], true)) {
            $method = null;
        }

        return [
            'q' => trim((string) $request->query('q', '')) ?: null,
            'year' => $year,
            'month' => $month,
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

    protected function buildCurrentDoctorHonorRows(array $filters): Collection
    {
        $utangCode = $this->resolveCoaByName('Utang Jasa Dokter');
        $start = Carbon::createMidnightDate($filters['year'], $filters['month'], 1)->startOfMonth()->toDateString();
        $end = Carbon::createMidnightDate($filters['year'], $filters['month'], 1)->endOfMonth()->toDateString();

        $earned = JurnalEntry::query()
            ->select('transaksi_penjualans.id_dokter', DB::raw('SUM(jurnal_entries.nominal) as total'))
            ->join('pembayarans', function ($join) {
                $join->on('pembayarans.id_pembayaran', '=', 'jurnal_entries.ref_id')
                    ->where('jurnal_entries.ref_type', '=', 'payment');
            })
            ->join('transaksi_penjualans', 'transaksi_penjualans.id_transaksi', '=', 'pembayarans.id_transaksi')
            ->where('jurnal_entries.kode_akun', $utangCode)
            ->where('jurnal_entries.posisi_dr_cr', 'K')
            ->whereBetween('jurnal_entries.tgl_jurnal', [$start, $end])
            ->whereNotNull('transaksi_penjualans.id_dokter')
            ->groupBy('transaksi_penjualans.id_dokter')
            ->pluck('total', 'id_dokter');

        $period = sprintf('%04d-%02d', $filters['year'], $filters['month']);
        $paid = JurnalEntry::query()
            ->select('assignment', DB::raw('SUM(nominal) as total'))
            ->where('ref_type', 'doctor_fee_settlement')
            ->where('kode_akun', $utangCode)
            ->where('posisi_dr_cr', 'D')
            ->where('assignment', 'like', '%|period:'.$period)
            ->groupBy('assignment')
            ->get()
            ->mapWithKeys(function ($row) {
                if (! str_starts_with((string) $row->assignment, 'doctor_id:')) return [];
                $doctorId = explode('|', $row->assignment, 2)[0] ?? '';
                return [substr($doctorId, strlen('doctor_id:')) => (int) $row->total];
            });

        $doctorIds = $earned->keys()->merge($paid->keys())->filter()->unique()->values();
        $doctors = Dokter::with('user')->whereIn('id_dokter', $doctorIds)
            ->when($filters['q'], fn ($query) => $query->whereHas('user', fn ($q) => $q->where('name', 'like', '%'.$filters['q'].'%')))
            ->get()->keyBy('id_dokter');
        $doctorIds = $doctors->keys();

        return $doctorIds->map(function ($doctorId) use ($earned, $paid, $doctors) {
            $honorEarned = (int) ($earned[$doctorId] ?? 0);
            $honorPaid = (int) ($paid[$doctorId] ?? 0);
            $outstanding = max($honorEarned - $honorPaid, 0);
            return (object) [
                'dokter_id' => $doctorId,
                'dokter' => $doctors[$doctorId] ?? null,
                'honor_timbul' => $honorEarned,
                'honor_dibayar' => $honorPaid,
                'sisa_honor' => $outstanding,
                'status_honor' => $outstanding > 0 ? 'Belum Dibayar' : 'Sudah Dibayar',
            ];
        })->sortBy(fn ($row) => $row->dokter?->user?->name ?? '')->values();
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
