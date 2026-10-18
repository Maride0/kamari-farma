<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\DoctorFeeSettlement;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class DoctorFeeSettlementService
{
    private const REF_TYPE = 'doctor_fee_settlement';

    public const LEGACY_BLOCK_REASON = 'Periode ini memiliki pembayaran honor lama yang belum dapat dicocokkan dengan rincian hak honor. Pembayaran otomatis diblokir agar honor tidak dibayar dua kali; rekonsiliasi historis diperlukan.';

    public function settle(string $doctorId, int $year, int $month, string $source, ?string $note = null, ?User $actor = null): array
    {
        $period = $this->period($year, $month);
        if (! in_array($source, ['cash', 'bank'], true)) {
            throw new RuntimeException('Sumber pembayaran fee dokter tidak valid.');
        }
        if ($actor !== null) {
            abort_unless($actor->role === 'admin' && $actor->status === 'active', 403);
        }

        return DB::transaction(function () use ($doctorId, $year, $month, $period, $source, $note, $actor) {
            // First database read is a CURRENT locking read of a stable parent.
            // This serializes even empty periods and avoids a stale repeatable-read
            // snapshot after waiting for another settlement request to commit.
            $doctor = Dokter::whereKey($doctorId)->lockForUpdate()->firstOrFail();
            $liabilityCode = $this->liabilityCode();
            $assignment = 'doctor_id:'.$doctorId.'|period:'.$period->format('Y-m');
            if ($this->legacyBlockedDoctors([$doctorId], $year, $month)->isNotEmpty()) {
                throw new RuntimeException(self::LEGACY_BLOCK_REASON);
            }

            // Journal IDs, not payment totals or estimated percentages, are the
            // entitlement identities. A payment can have several credit lines.
            $entitlements = DB::table('jurnal_entries as j')
                ->join('pembayarans as p', 'p.id_pembayaran', '=', 'j.ref_id')
                ->join('transaksi_penjualans as t', 't.id_transaksi', '=', 'p.id_transaksi')
                ->leftJoin('pasiens as patient', 'patient.id_pasien', '=', 't.id_pasien')
                ->where('j.ref_type', 'payment')->where('j.kode_akun', $liabilityCode)
                ->where('j.posisi_dr_cr', 'K')->where('j.nominal', '>', 0)
                ->where('t.id_dokter', $doctorId)
                ->whereBetween('j.tgl_jurnal', [$period->toDateString(), $period->copy()->endOfMonth()->toDateString()])
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('doctor_fee_settlement_details as d')
                    ->whereColumn('d.entitlement_journal_entry_id', 'j.id'))
                ->select('j.id', 'j.ref_id', 'j.nominal', 'j.tgl_jurnal', 't.id_transaksi', 't.no_transaksi',
                    't.id_pasien', 't.id_rme', 'patient.nama_pasien', 'patient.no_rm')
                ->orderBy('j.id')->lockForUpdate()->get();

            if ($entitlements->isEmpty()) {
                $existing = DoctorFeeSettlement::where('doctor_id', $doctorId)->where('period_year', $year)
                    ->where('period_month', $month)->latest('id')->first();
                if ($existing) {
                    return ['ref_id' => $existing->settlement_reference, 'settlement_id' => $existing->id,
                        'amount' => 0, 'already_exists' => true];
                }
                throw new RuntimeException('Tidak ada fee dokter yang dapat dicairkan pada periode tersebut.');
            }

            $total = (int) $entitlements->sum('nominal');
            if ($total <= 0) {
                throw new RuntimeException('Nilai pembayaran honor harus lebih besar dari nol.');
            }
            $assetCode = $source === 'cash' ? app(AccountingAccountResolver::class)->cash() : app(AccountingAccountResolver::class)->bank();
            $account = Coa::whereKey($assetCode)->firstOrFail();
            $doctor->load('user');
            $paidAt = now();
            $reference = 'HF-'.Str::ulid(); // 29 characters: fits existing journal ref_id(30).
            $settlement = DoctorFeeSettlement::create([
                'doctor_id' => $doctorId, 'doctor_name_snapshot' => $doctor->user?->name ?? 'Dokter',
                'period_year' => $year, 'period_month' => $month, 'total_amount' => $total,
                'payment_source' => $source, 'payment_account_code' => $assetCode,
                'payment_account_name_snapshot' => $account->nama_akun, 'paid_at' => $paidAt, 'note' => $note,
                'settlement_reference' => $reference, 'created_by' => $actor?->id, 'payer_name_snapshot' => $actor?->name,
                'facility_name_snapshot' => trim((string) Setting::get('apotek_name', '')) ?: 'Apotek Kamari Farma',
                'facility_address_snapshot' => Setting::get('apotek_address'),
                'facility_phone_snapshot' => Setting::get('apotek_phone'), 'facility_sia_snapshot' => Setting::get('apotek_sia'),
            ]);

            // This is a GROSS snapshot only. No net base or historical percentage
            // is inferred. If several credits share a payment, gross repeats on
            // those details and must be grouped by payment in any future recap.
            $gross = DB::table('detail_transaksis')->whereIn('id_transaksi', $entitlements->pluck('id_transaksi')->unique())
                ->where('id_item', 'JSA001')->where('subtotal', '>', 0)
                ->orderBy('id_detail')->lockForUpdate()->get()->groupBy('id_transaksi')
                ->map(fn ($rows) => (int) $rows->sum('subtotal'));
            foreach ($entitlements as $entitlement) {
                $settlement->details()->create([
                    'entitlement_journal_entry_id' => $entitlement->id, 'payment_id' => $entitlement->ref_id,
                    'transaction_id' => $entitlement->id_transaksi, 'transaction_number_snapshot' => $entitlement->no_transaksi,
                    'entitlement_amount' => (int) $entitlement->nominal,
                    'consultation_gross_snapshot' => $gross[$entitlement->id_transaksi] ?? 0,
                    'patient_id' => $entitlement->id_pasien, 'patient_name_snapshot' => $entitlement->nama_pasien,
                    'patient_no_rm_snapshot' => $entitlement->no_rm, 'rme_id_snapshot' => $entitlement->id_rme,
                    'recognition_date' => $entitlement->tgl_jurnal,
                ]);
            }
            if ((int) $settlement->details()->sum('entitlement_amount') !== $total) {
                throw new RuntimeException('Total rincian honor tidak sesuai pembayaran.');
            }

            $description = 'Pencairan honor dokter '.$settlement->doctor_name_snapshot.' ('.$doctorId.') periode '.$period->format('m/Y');
            if ($note) {
                $description .= ' - '.$note;
            }
            // The separate note remains complete; the existing journal label is varchar(255).
            $description = Str::limit($description, 255, '');
            $base = ['tgl_jurnal' => $paidAt->toDateString(), 'ref_type' => self::REF_TYPE, 'ref_id' => $reference,
                'doctor_fee_settlement_id' => $settlement->id, 'keterangan' => $description,
                'nominal' => $total, 'assignment' => $assignment, 'created_at' => $paidAt, 'updated_at' => $paidAt];
            $entries = [
                $base + ['kode_akun' => $liabilityCode, 'posisi_dr_cr' => 'D'],
                $base + ['kode_akun' => $assetCode, 'posisi_dr_cr' => 'K'],
            ];
            if (collect($entries)->where('posisi_dr_cr', 'D')->sum('nominal') !== collect($entries)->where('posisi_dr_cr', 'K')->sum('nominal')) {
                throw new RuntimeException('Jurnal tidak balance.');
            }
            JurnalEntry::insert($entries);

            return ['ref_id' => $reference, 'settlement_id' => $settlement->id, 'amount' => $total,
                'outstanding_before' => $total, 'period' => $period->format('Y-m')];
        }, 3);
    }

    /** Legacy journals stay valid totals, but unidentified membership is never guessed. */
    public function legacyBlockedDoctors(array $doctorIds, int $year, int $month): Collection
    {
        $period = $this->period($year, $month)->format('Y-m');

        return JurnalEntry::where('ref_type', self::REF_TYPE)->whereNull('doctor_fee_settlement_id')
            ->where('kode_akun', $this->liabilityCode())->where('posisi_dr_cr', 'D')->where('nominal', '>', 0)
            ->where('assignment', 'like', 'doctor_id:%|period:'.$period)->pluck('assignment')
            ->map(fn ($value) => substr(explode('|', $value, 2)[0], strlen('doctor_id:')))
            ->intersect($doctorIds)->unique()->values();
    }

    /** Paid totals use structural identity for new events, original assignments for legacy. */
    public function settledTotalsForPeriod(int $year, int $month): Collection
    {
        $period = $this->period($year, $month)->format('Y-m');
        $code = $this->liabilityCode();
        $legacy = JurnalEntry::where('ref_type', self::REF_TYPE)->whereNull('doctor_fee_settlement_id')
            ->where('kode_akun', $code)->where('posisi_dr_cr', 'D')
            ->where('assignment', 'like', '%|period:'.$period)->select('assignment')->selectRaw('SUM(nominal) as total')
            ->groupBy('assignment')->get()->mapWithKeys(function ($row) {
                if (! str_starts_with((string) $row->assignment, 'doctor_id:')) {
                    return [];
                }

                return [substr(explode('|', $row->assignment, 2)[0], strlen('doctor_id:')) => (int) $row->total];
            });
        $new = DB::table('jurnal_entries as j')->join('doctor_fee_settlements as s', 's.id', '=', 'j.doctor_fee_settlement_id')
            ->where('j.ref_type', self::REF_TYPE)->where('j.kode_akun', $code)->where('j.posisi_dr_cr', 'D')
            ->where('s.period_year', $year)->where('s.period_month', $month)
            ->select('s.doctor_id')->selectRaw('SUM(j.nominal) as total')->groupBy('s.doctor_id')->pluck('total', 'doctor_id');
        foreach ($new as $doctorId => $amount) {
            $legacy[$doctorId] = (int) ($legacy[$doctorId] ?? 0) + (int) $amount;
        }

        return $legacy;
    }

    public function currentPayableForPeriod(string $doctorId, int $year, int $month): int
    {
        $period = $this->period($year, $month);
        $owed = (int) DB::table('jurnal_entries as j')->join('pembayarans as p', 'p.id_pembayaran', '=', 'j.ref_id')
            ->join('transaksi_penjualans as t', 't.id_transaksi', '=', 'p.id_transaksi')
            ->where('j.ref_type', 'payment')->where('j.kode_akun', $this->liabilityCode())->where('j.posisi_dr_cr', 'K')
            ->where('t.id_dokter', $doctorId)->whereBetween('j.tgl_jurnal', [$period->toDateString(), $period->copy()->endOfMonth()->toDateString()])->sum('j.nominal');

        return max($owed - (int) ($this->settledTotalsForPeriod($year, $month)[$doctorId] ?? 0), 0);
    }

    private function period(int $year, int $month): Carbon
    {
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            throw new RuntimeException('Periode honor dokter tidak valid.');
        }

        return Carbon::createMidnightDate($year, $month, 1);
    }

    private function liabilityCode(): string
    {
        return Coa::where('nama_akun', 'Utang Jasa Dokter')->firstOrFail()->kode_akun;
    }
}
