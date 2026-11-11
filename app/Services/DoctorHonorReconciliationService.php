<?php

namespace App\Services;

use App\Models\Coa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DoctorHonorReconciliationService
{
    /** Add read-only payment-event details to the existing monthly report summaries. */
    public function forReportRows(Collection $reportRows, int $year, int $month): Collection
    {
        if ($reportRows->isEmpty()) {
            return collect();
        }

        $period = CarbonImmutable::create($year, $month, 1)->startOfDay();
        $liabilityCode = Coa::where('nama_akun', 'Utang Jasa Dokter')->firstOrFail()->kode_akun;

        // Group BEFORE joining sales details: multiple consultation lines must not
        // multiply the persisted liability, and one payment remains one event.
        $entitlements = DB::table('jurnal_entries')
            ->select('ref_id')
            ->selectRaw('MIN(tgl_jurnal) as recognition_date, SUM(nominal) as honor')
            ->where('ref_type', 'payment')
            ->where('kode_akun', $liabilityCode)
            ->where('posisi_dr_cr', 'K')
            ->whereBetween('tgl_jurnal', [$period->toDateString(), $period->endOfMonth()->toDateString()])
            ->groupBy('ref_id');

        $consultations = DB::table('detail_transaksis')
            ->select('id_transaksi')
            ->selectRaw('SUM(subtotal) as consultation_gross')
            ->where('id_item', 'JSA001')
            ->where('subtotal', '>', 0)
            ->groupBy('id_transaksi');

        $details = DB::query()->fromSub($entitlements, 'entitlements')
            ->join('pembayarans as payments', 'payments.id_pembayaran', '=', 'entitlements.ref_id')
            ->join('transaksi_penjualans as transactions', 'transactions.id_transaksi', '=', 'payments.id_transaksi')
            ->leftJoin('pasiens as patients', 'patients.id_pasien', '=', 'transactions.id_pasien')
            ->leftJoinSub($consultations, 'consultations', 'consultations.id_transaksi', '=', 'transactions.id_transaksi')
            ->whereIn('transactions.id_dokter', $reportRows->pluck('dokter_id'))
            ->select('transactions.id_dokter', 'payments.id_pembayaran', 'transactions.id_transaksi',
                'transactions.no_transaksi', 'patients.nama_pasien', 'patients.no_rm',
                'entitlements.recognition_date', 'entitlements.honor')
            ->selectRaw('COALESCE(consultations.consultation_gross, 0) as consultation_gross')
            ->orderBy('entitlements.recognition_date')
            ->orderBy('payments.id_pembayaran')
            ->get()->groupBy('id_dokter');

        $blocked = app(DoctorFeeSettlementService::class)->legacyBlockedDoctors($reportRows->pluck('dokter_id')->all(), $year, $month);
        $validSettlements = app(DoctorHonorDetailStatusService::class)->annotate(
            $details->flatten(1), $liabilityCode, $period->toDateString(), $period->endOfMonth()->toDateString(), $blocked
        );

        $settlements = \App\Models\DoctorFeeSettlement::whereIn('doctor_id', $reportRows->pluck('dokter_id'))
            ->where('period_year', $year)->where('period_month', $month)
            ->orderBy('paid_at')->orderBy('id')->get()->groupBy('doctor_id');
        $settlements->flatten(1)->each(function ($settlement) use ($validSettlements) {
            $settlement->status_verified = $validSettlements[$settlement->id] ?? false;
        });

        return $reportRows->mapWithKeys(function ($summary) use ($details, $blocked, $settlements) {
            $summary->settlement_blocked = $blocked->contains($summary->dokter_id);
            $rows = $details->get($summary->dokter_id, collect());

            return [$summary->dokter_id => [
                'rows' => $rows,
                'settlements' => $settlements->get($summary->dokter_id, collect()),
                'settlement_block_reason' => $summary->settlement_blocked ? DoctorFeeSettlementService::LEGACY_BLOCK_REASON : null,
                'event_count' => $rows->count(),
                'consultation_gross' => (int) $rows->sum('consultation_gross'),
                // Reuse the existing report's accounting totals, including its
                // settlement assignment matching and non-negative remainder.
                'honor_timbul' => $summary->honor_timbul,
                'honor_dibayar' => $summary->honor_dibayar,
                'sisa_honor' => $summary->sisa_honor,
                'honor_lunas' => (int) $rows->sum('honor_paid'),
                'honor_belum_lunas' => (int) $rows->sum('honor_outstanding'),
                'honor_unverified' => (int) $rows->sum('honor_unverified'),
                'status_review_count' => $rows->where('honor_status', 'review')->count(),
                'status_totals_reconcile' => (int) $rows->sum('honor') === $summary->honor_timbul
                    && (int) $rows->sum('honor_paid') === $summary->honor_dibayar
                    && (int) $rows->sum('honor_outstanding') === $summary->sisa_honor
                    && (int) $rows->sum('honor_unverified_count') === 0,
            ]];
        });
    }
}
