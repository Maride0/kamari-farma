<?php

namespace App\Services;

use App\Models\DoctorFeeSettlement;
use App\Models\DoctorFeeSettlementDetail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only evidence classification. Never allocates aggregate settlements to transactions. */
class DoctorHonorDetailStatusService
{
    public function annotate(Collection $rows, string $liabilityCode, string $start, string $end, Collection $legacyDoctors): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $entitlements = DB::table('jurnal_entries')->where('ref_type', 'payment')
            ->where('kode_akun', $liabilityCode)->where('posisi_dr_cr', 'K')
            ->whereBetween('tgl_jurnal', [$start, $end])->whereIn('ref_id', $rows->pluck('id_pembayaran'))
            ->get()->groupBy('ref_id');
        $memberships = DoctorFeeSettlementDetail::whereIn('entitlement_journal_entry_id', $entitlements->flatten(1)->pluck('id'))
            ->get()->groupBy('entitlement_journal_entry_id');
        // No paid_at filter: an October obligation may be settled in November or later.
        $settlements = DoctorFeeSettlement::with(['details.entitlement', 'details.payment', 'details.transaction', 'journalEntries'])
            ->whereIn('id', $memberships->flatten(1)->pluck('settlement_id')->unique())->get()->keyBy('id');
        $valid = $settlements->map(fn ($settlement) => $this->isPosted($settlement, $liabilityCode));

        foreach ($rows as $row) {
            $paid = $outstanding = $unverified = 0;
            $unverifiedCount = 0;
            $dates = [];
            foreach ($entitlements->get($row->id_pembayaran, collect()) as $entitlement) {
                $amount = (int) $entitlement->nominal;
                $links = $memberships->get($entitlement->id, collect());
                if ($amount <= 0) {
                    $unverified += $amount;
                    $unverifiedCount++;
                } elseif ($links->isEmpty() && ! $legacyDoctors->contains($row->id_dokter)) {
                    $outstanding += $amount;
                } elseif ($links->count() === 1 && ($valid[$links->first()->settlement_id] ?? false)) {
                    $paid += $amount;
                    $dates[] = $settlements[$links->first()->settlement_id]->getRawOriginal('paid_at');
                } else {
                    $unverified += $amount;
                    $unverifiedCount++;
                }
            }

            $row->honor_paid = $paid;
            $row->honor_outstanding = $outstanding;
            $row->honor_unverified = $unverified;
            $row->honor_unverified_count = $unverifiedCount;
            $row->honor_status = match (true) {
                $paid === (int) $row->honor && $paid > 0 && $outstanding === 0 && $unverifiedCount === 0 => 'paid',
                $outstanding === (int) $row->honor && $outstanding > 0 && $paid === 0 && $unverifiedCount === 0 => 'outstanding',
                default => 'review',
            };
            // If several complete journal obligations share a payment, the last actual
            // settlement date is the date that all of that row's obligations became paid.
            $row->honor_paid_at = $row->honor_status === 'paid' ? max($dates) : null;
            $row->honor_status_note = $row->honor_status !== 'review' ? null : (
                $paid > 0 && $outstanding > 0 && $unverifiedCount === 0
                    ? 'Bukti pelunasan hanya mencakup sebagian jurnal honor transaksi ini. Perlu rekonsiliasi.'
                    : 'Bukti rincian pembayaran honor belum lengkap atau tidak sesuai. Perlu rekonsiliasi.'
            );
        }

        return $valid;
    }

    private function isPosted(DoctorFeeSettlement $settlement, string $liabilityCode): bool
    {
        $details = $settlement->details;
        $journals = $settlement->journalEntries;
        $debit = $journals->where('posisi_dr_cr', 'D');
        $credit = $journals->where('posisi_dr_cr', 'K');
        $paidAt = $settlement->getRawOriginal('paid_at');
        if (! $this->validDate($paidAt, true) || $settlement->total_amount <= 0
            || trim((string) $settlement->settlement_reference) === ''
            || ! in_array($settlement->payment_source, ['cash', 'bank'], true)
            || ! $settlement->payment_account_code || $settlement->payment_account_code === $liabilityCode
            || $details->isEmpty() || $details->pluck('entitlement_journal_entry_id')->unique()->count() !== $details->count()
            || (int) $details->sum('entitlement_amount') !== $settlement->total_amount
            || $journals->count() !== 2 || $debit->count() !== 1 || $credit->count() !== 1
            || $debit->first()->kode_akun !== $liabilityCode
            || $credit->first()->kode_akun !== $settlement->payment_account_code) {
            return false;
        }
        if (! $journals->every(fn ($entry) => $entry->ref_type === 'doctor_fee_settlement'
            && $entry->ref_id === $settlement->settlement_reference
            && $entry->nominal === $settlement->total_amount
            && $this->validDate($entry->getRawOriginal('tgl_jurnal'))
            && substr($entry->getRawOriginal('tgl_jurnal'), 0, 10) === substr($paidAt, 0, 10))) {
            return false;
        }

        return $details->every(function ($detail) use ($settlement, $liabilityCode) {
            $entry = $detail->entitlement;
            $recognition = $detail->getRawOriginal('recognition_date');

            return $entry && $detail->payment && $detail->transaction && $detail->entitlement_amount > 0
                && $entry->ref_type === 'payment' && $entry->kode_akun === $liabilityCode && $entry->posisi_dr_cr === 'K'
                && $entry->nominal === $detail->entitlement_amount && $entry->ref_id === $detail->payment_id
                && $detail->payment->id_transaksi === $detail->transaction_id
                && $detail->transaction->id_dokter === $settlement->doctor_id
                && $this->validDate($recognition) && $this->validDate($entry->getRawOriginal('tgl_jurnal'))
                && substr($entry->getRawOriginal('tgl_jurnal'), 0, 10) === substr($recognition, 0, 10)
                && substr($recognition, 0, 7) === sprintf('%04d-%02d', $settlement->period_year, $settlement->period_month);
        });
    }

    private function validDate(mixed $value, bool $withTime = false): bool
    {
        $pattern = $withTime
            ? '/^(\d{4})-(\d{2})-(\d{2}) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/'
            : '/^(\d{4})-(\d{2})-(\d{2})(?: ([01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$/';

        return is_string($value) && preg_match($pattern, $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
