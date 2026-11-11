<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only analytics. Amounts use the repository's integer-rupiah journal/payment precision. */
class AdminRevenueAnalyticsService
{
    public const ACCOUNTS = [
        '411' => 'Penjualan Obat',
        '412' => 'Pendapatan Jasa Konsultasi',
        '413' => 'Pendapatan Jasa Laboratorium',
        '415' => 'Pendapatan Jasa Racik',
        '416' => 'Penjualan Bahan Kemasan',
        '417' => 'Penjualan Bahan/Alat Medis',
        '418' => 'Pendapatan Tindakan Medis',
    ];

    public const COLORS = [
        '411' => '#1d4ed8', '412' => '#0f766e', '413' => '#7c3aed',
        '415' => '#b45309', '416' => '#be185d', '417' => '#0369a1', '418' => '#4d7c0f',
        'other' => '#475569', 'discount' => '#be123c',
    ];

    public const ISSUES = [
        'missing' => 'Jurnal pembayaran belum tersedia',
        'invalid_entry' => 'Sisi atau nominal jurnal tidak valid',
        'unmapped_account' => 'Akun jurnal tidak dikenal atau jenis akun tidak sesuai',
        'unbalanced' => 'Jumlah debit dan kredit tidak seimbang',
        'incomplete' => 'Komponen pengakuan atau penerimaan tidak lengkap',
        'reconciliation' => 'Pendapatan dan hak dokter tidak cocok dengan pembayaran',
    ];

    public function summarize(Builder $payments, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->analyze($payments, $start, $end);
    }

    /** Same journal/reconciliation policy without allocating a calendar trend for all history. */
    public function summarizePayments(Builder $payments): array
    {
        return $this->analyze($payments, null, null);
    }

    private function analyze(Builder $payments, ?CarbonImmutable $start, ?CarbonImmutable $end): array
    {
        $accounts = DB::table('coas')->get(['kode_akun', 'nama_akun', 'tipe'])->keyBy('kode_akun');
        $accountWarnings = [];
        foreach (self::ACCOUNTS + ['414' => 'Potongan Penjualan'] as $code => $expected) {
            $account = $accounts->get($code);
            if (! $account || ! in_array($account->tipe, ['pendapatan', 'revenue'], true)) {
                $accountWarnings[] = "Akun {$code} belum tersedia sebagai akun pendapatan yang valid.";
            } elseif ($account->nama_akun !== $expected) {
                $accountWarnings[] = "Nama akun {$code} mengikuti COA saat ini: {$account->nama_akun}.";
            }
        }

        // Sum legitimate split lines before any join: no transaction-detail/racikan fan-out.
        // The persisted schema has no payment posting-event identity. Repeated account/side,
        // amount, description, or timestamps cannot prove duplication; validate group totals.
        $lines = DB::table('jurnal_entries as j')
            ->joinSub((clone $payments)->select('p.id_pembayaran'), 'selected', 'selected.id_pembayaran', '=', 'j.ref_id')
            ->where('j.ref_type', 'payment')
            ->groupBy('j.ref_id', 'j.kode_akun', 'j.posisi_dr_cr')
            ->select('j.ref_id', 'j.kode_akun', 'j.posisi_dr_cr')
            ->selectRaw('SUM(j.nominal) AS amount, COUNT(*) AS row_count')
            ->selectRaw("SUM(CASE WHEN j.nominal IS NULL OR j.nominal <= 0 OR j.posisi_dr_cr NOT IN ('D', 'K') OR j.posisi_dr_cr IS NULL THEN 1 ELSE 0 END) AS invalid_rows");

        $revenue = "c.tipe IN ('pendapatan', 'revenue') AND l.kode_akun NOT IN ('111','112','113','212','414','521')";
        $signed = "CASE WHEN l.posisi_dr_cr = 'K' THEN l.amount ELSE -l.amount END";
        $known = implode(',', array_map(fn ($code) => "'{$code}'", array_keys(self::ACCOUNTS)));
        $journalTotals = DB::query()->fromSub(clone $lines, 'l')
            ->leftJoin('coas as c', 'c.kode_akun', '=', 'l.kode_akun')
            ->groupBy('l.ref_id')->select('l.ref_id')
            ->selectRaw('SUM(l.row_count) AS journal_rows, SUM(l.invalid_rows) AS invalid_rows')
            ->selectRaw("SUM(CASE WHEN l.posisi_dr_cr = 'D' THEN l.amount ELSE 0 END) AS debits")
            ->selectRaw("SUM(CASE WHEN l.posisi_dr_cr = 'K' THEN l.amount ELSE 0 END) AS credits")
            ->selectRaw("SUM(CASE WHEN {$revenue} THEN {$signed} ELSE 0 END) AS revenue")
            ->selectRaw("SUM(CASE WHEN {$revenue} THEN l.row_count ELSE 0 END) AS revenue_rows")
            ->selectRaw("SUM(CASE WHEN l.kode_akun = '414' THEN -({$signed}) ELSE 0 END) AS discount")
            ->selectRaw("SUM(CASE WHEN l.kode_akun = '212' THEN {$signed} ELSE 0 END) AS doctor_liability")
            ->selectRaw("SUM(CASE WHEN c.tipe IN ('aset','asset') THEN -({$signed}) ELSE 0 END) AS assets")
            ->selectRaw("SUM(CASE WHEN l.kode_akun = '521' THEN -({$signed}) ELSE 0 END) AS mdr")
            ->selectRaw("SUM(CASE WHEN c.kode_akun IS NULL OR c.tipe IS NULL OR c.tipe NOT IN ('aset','asset','kewajiban','liability','ekuitas','equity','pendapatan','revenue','beban','expense')
                OR (l.kode_akun IN ({$known},'414') AND c.tipe NOT IN ('pendapatan','revenue'))
                OR (l.kode_akun = '212' AND c.tipe NOT IN ('kewajiban','liability'))
                OR (l.kode_akun IN ('111','112','113') AND c.tipe NOT IN ('aset','asset'))
                OR (l.kode_akun = '521' AND c.tipe NOT IN ('beban','expense')) THEN 1 ELSE 0 END) AS unknown_accounts");

        $legacy = DB::table('jurnal_entries as legacy')
            ->joinSub((clone $payments)->select('p.id_transaksi'), 'selected', 'selected.id_transaksi', '=', 'legacy.ref_id')
            ->where('legacy.ref_type', 'revenue')->groupBy('legacy.ref_id')
            ->select('legacy.ref_id')->selectRaw('COUNT(*) AS legacy_rows');
        $base = (clone $payments)
            ->leftJoinSub($journalTotals, 'j', 'j.ref_id', '=', 'p.id_pembayaran')
            ->leftJoinSub($legacy, 'legacy', 'legacy.ref_id', '=', 'p.id_transaksi')
            ->select('p.id_pembayaran', 'p.id_transaksi', 'p.tgl_pembayaran', 'p.gross_amount')
            ->selectRaw('COALESCE(legacy.legacy_rows, 0) AS legacy_rows');
        foreach (['journal_rows', 'invalid_rows', 'debits', 'credits', 'revenue', 'revenue_rows', 'discount', 'doctor_liability', 'assets', 'mdr', 'unknown_accounts'] as $field) {
            $base->selectRaw("COALESCE(j.{$field}, 0) AS {$field}");
        }
        $coverage = DB::query()->fromSub($base, 'candidate')->select('candidate.*')->selectRaw("CASE
            WHEN journal_rows = 0 THEN 'missing'
            WHEN invalid_rows > 0 THEN 'invalid_entry'
            WHEN unknown_accounts > 0 THEN 'unmapped_account'
            WHEN debits <> credits THEN 'unbalanced'
            WHEN gross_amount <= 0 OR debits <= 0 OR assets + mdr <> gross_amount
                OR (revenue_rows = 0 AND doctor_liability <= 0) THEN 'incomplete'
            WHEN revenue - discount + doctor_liability <> gross_amount THEN 'reconciliation'
            ELSE 'covered' END AS coverage_status");

        $summary = DB::query()->fromSub(clone $coverage, 'coverage')
            ->selectRaw('COUNT(*) AS payment_count, COALESCE(SUM(gross_amount), 0) AS receipts')
            ->selectRaw("COALESCE(SUM(CASE WHEN coverage_status = 'covered' THEN 1 ELSE 0 END),0) AS covered_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN coverage_status = 'covered' THEN gross_amount ELSE 0 END),0) AS covered_receipts")
            ->selectRaw("COALESCE(SUM(CASE WHEN coverage_status = 'missing' THEN 1 ELSE 0 END),0) AS missing_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN coverage_status = 'covered' THEN doctor_liability ELSE 0 END),0) AS doctor_liability")
            ->selectRaw('COALESCE(SUM(CASE WHEN legacy_rows > 0 THEN 1 ELSE 0 END),0) AS legacy_count')->first();
        $diagnostics = DB::query()->fromSub(clone $coverage, 'coverage')->where('coverage_status', '<>', 'covered')
            ->orderBy('tgl_pembayaran')->orderBy('id_pembayaran')->limit(10)->get()
            ->map(fn ($row) => [
                'payment_id' => $row->id_pembayaran, 'transaction_id' => $row->id_transaksi,
                'reason' => self::ISSUES[$row->coverage_status], 'status' => $row->coverage_status,
                'receipt' => (int) $row->gross_amount, 'debits' => (int) $row->debits, 'credits' => (int) $row->credits,
                'difference' => (int) $row->gross_amount - ((int) $row->revenue - (int) $row->discount + (int) $row->doctor_liability),
                'legacy_rows' => (int) $row->legacy_rows,
            ])->all();

        $movements = DB::query()->fromSub(clone $lines, 'l')
            ->joinSub(DB::query()->fromSub(clone $coverage, 'coverage')->where('coverage_status', 'covered'), 'p', 'p.id_pembayaran', '=', 'l.ref_id')
            ->leftJoin('coas as c', 'c.kode_akun', '=', 'l.kode_akun')
            ->where(fn ($query) => $query->whereRaw($revenue)->orWhereIn('l.kode_akun', ['414', '212']))
            ->select('l.kode_akun')->selectRaw("DATE(p.tgl_pembayaran) AS payment_date, SUM({$signed}) AS amount")
            ->groupBy('l.kode_akun')->groupByRaw('DATE(p.tgl_pembayaran)')->get();

        $dates = [];
        for ($day = $start; $day !== null && $day < $end; $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }
        $categories = [];
        foreach (self::ACCOUNTS as $code => $fallback) {
            $categories[(string) $code] = ['code' => (string) $code, 'name' => $accounts->get($code)?->nama_akun ?? $fallback, 'amount' => 0, 'color' => self::COLORS[$code]];
        }
        $categories['other'] = ['code' => 'other', 'name' => 'Pendapatan Lainnya', 'amount' => 0, 'color' => self::COLORS['other']];
        $daily = array_fill_keys($dates, array_fill_keys(array_keys($categories), 0) + ['discount' => 0]);
        $otherAccounts = [];
        $discount = 0;
        foreach ($movements as $movement) {
            $code = (string) $movement->kode_akun;
            $amount = (int) $movement->amount;
            if ($code === '212') {
                continue;
            }
            if ($code === '414') {
                $discount -= $amount;
                // Trend shows the adjustment's economic sign, not another positive revenue source.
                if (isset($daily[$movement->payment_date])) {
                    $daily[$movement->payment_date]['discount'] += $amount;
                }

                continue;
            }
            $category = isset(self::ACCOUNTS[$code]) ? $code : 'other';
            $categories[$category]['amount'] += $amount;
            if (isset($daily[$movement->payment_date])) {
                $daily[$movement->payment_date][$category] += $amount;
            }
            if ($category === 'other') {
                $otherAccounts[$code] ??= ['code' => $code, 'name' => $accounts->get($code)?->nama_akun ?? $code, 'amount' => 0];
                $otherAccounts[$code]['amount'] += $amount;
            }
        }
        ksort($otherAccounts, SORT_NATURAL);
        $recorded = array_sum(array_column($categories, 'amount'));
        $net = $recorded - $discount;
        $flaggedCount = (int) $summary->payment_count - (int) $summary->covered_count;

        return [
            'dates' => $dates, 'categories' => array_values($categories), 'other_accounts' => array_values($otherAccounts),
            'recorded' => $recorded, 'discount' => $discount, 'net' => $net,
            'series' => array_map(fn ($category) => $category + ['values' => array_column($daily, $category['code'])], array_values($categories + [
                'discount' => ['code' => 'discount', 'name' => 'Potongan Penjualan (pengurang)', 'amount' => -$discount, 'color' => self::COLORS['discount']],
            ])),
            'coverage' => [
                'payment_count' => (int) $summary->payment_count, 'covered_count' => (int) $summary->covered_count,
                'missing_count' => (int) $summary->missing_count, 'flagged_count' => $flaggedCount,
                'receipts' => (int) $summary->receipts, 'covered_receipts' => (int) $summary->covered_receipts,
                'excluded_receipts' => (int) $summary->receipts - (int) $summary->covered_receipts,
                'doctor_liability' => (int) $summary->doctor_liability,
                'difference' => (int) $summary->covered_receipts - ($net + (int) $summary->doctor_liability),
                'legacy_count' => (int) $summary->legacy_count, 'diagnostics' => $diagnostics,
            ],
            'account_warnings' => $accountWarnings,
        ];
    }
}
