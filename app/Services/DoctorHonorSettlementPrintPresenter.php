<?php

namespace App\Services;

use App\Models\DoctorFeeSettlement;
use Illuminate\Validation\ValidationException;

class DoctorHonorSettlementPrintPresenter
{
    /** Printed facts come exclusively from persisted event snapshots, never live masters. */
    public function present(DoctorFeeSettlement $settlement): array
    {
        $settlement->load(['details', 'journalEntries']);
        $details = $settlement->details;
        $total = $details->sum('entitlement_amount');
        $valid = $settlement->exists
            && trim((string) $settlement->settlement_reference) !== ''
            && trim((string) $settlement->doctor_name_snapshot) !== ''
            && trim((string) $settlement->facility_name_snapshot) !== ''
            && $settlement->period_year >= 2000 && $settlement->period_year <= 2100
            && $settlement->period_month >= 1 && $settlement->period_month <= 12
            && $settlement->total_amount > 0 && $this->validDate($settlement->getRawOriginal('paid_at'), true)
            && in_array($settlement->payment_source, ['cash', 'bank'], true)
            && trim((string) $settlement->payment_account_code) !== ''
            && $settlement->payment_account_code !== '212'
            && trim((string) $settlement->payment_account_name_snapshot) !== ''
            && $details->isNotEmpty()
            && $details->pluck('entitlement_journal_entry_id')->unique()->count() === $details->count()
            && $details->every(fn ($detail) => (int) $detail->settlement_id === $settlement->id
                && $detail->entitlement_journal_entry_id > 0 && $detail->entitlement_amount > 0
                && $detail->consultation_gross_snapshot >= 0 && $this->validDate($detail->getRawOriginal('recognition_date'))
                && trim((string) $detail->transaction_number_snapshot) !== '')
            && $total === $settlement->total_amount;

        $journals = $settlement->journalEntries;
        $debits = $journals->where('posisi_dr_cr', 'D');
        $credits = $journals->where('posisi_dr_cr', 'K');
        $valid = $valid && $journals->count() === 2 && $debits->count() === 1 && $credits->count() === 1
            && $journals->every(fn ($entry) => (int) $entry->doctor_fee_settlement_id === $settlement->id
                && $entry->ref_type === 'doctor_fee_settlement'
                && $entry->ref_id === $settlement->settlement_reference
                && $entry->nominal === $settlement->total_amount
                && $this->validDate($entry->getRawOriginal('tgl_jurnal'))
                && $entry->tgl_jurnal?->toDateString() === $settlement->paid_at?->toDateString())
            && $debits->first()?->kode_akun === '212'
            && $credits->first()?->kode_akun === $settlement->payment_account_code;

        if (! $valid) {
            throw ValidationException::withMessages([
                'print' => 'Bukti honor belum dapat dicetak karena data settlement atau jurnal pembayarannya tidak lengkap atau tidak sesuai.',
            ]);
        }

        return [
            'settlement' => $settlement,
            'details' => $details,
            'eventCount' => $details->count(),
            'consultationGross' => $details->sum('consultation_gross_snapshot'),
            'honorTotal' => $total,
            'repeatedPayment' => $details->pluck('payment_id')->unique()->count() !== $details->count(),
            'periodLabel' => \Carbon\CarbonImmutable::create($settlement->period_year, $settlement->period_month, 1)
                ->locale('id')->translatedFormat('F Y'),
        ];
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
