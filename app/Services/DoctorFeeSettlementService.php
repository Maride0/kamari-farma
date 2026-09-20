<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DoctorFeeSettlementService
{
    private const REF_TYPE = 'doctor_fee_settlement';
    private const COA_UTANG_JASA_DOKTER_NAME = 'Utang Jasa Dokter';

    public function settle(string $doctorId, int $year, int $month, string $source, ?string $note = null): array
    {
        $period = $this->period($year, $month);
        if (! Dokter::whereKey($doctorId)->exists()) {
            throw new RuntimeException('Dokter tidak ditemukan.');
        }
        if (! in_array($source, ['cash', 'bank'], true)) {
            throw new RuntimeException('Sumber pembayaran fee dokter tidak valid.');
        }

        $refId = $this->buildRefId($doctorId, $period);
        $assignment = $this->doctorAssignment($doctorId, $period);
        $utangCode = $this->resolveCoaByName(self::COA_UTANG_JASA_DOKTER_NAME);
        return DB::transaction(function () use ($doctorId, $period, $refId, $assignment, $utangCode, $source, $note) {
            $paymentIds = JurnalEntry::query()
                ->join('pembayarans', function ($join) {
                    $join->on('pembayarans.id_pembayaran', '=', 'jurnal_entries.ref_id')
                        ->where('jurnal_entries.ref_type', '=', 'payment');
                })
                ->join('transaksi_penjualans', 'transaksi_penjualans.id_transaksi', '=', 'pembayarans.id_transaksi')
                ->where('jurnal_entries.kode_akun', $utangCode)
                ->where('jurnal_entries.posisi_dr_cr', 'K')
                ->where('transaksi_penjualans.id_dokter', $doctorId)
                ->whereBetween('jurnal_entries.tgl_jurnal', [$period->copy()->startOfMonth()->toDateString(), $period->copy()->endOfMonth()->toDateString()])
                ->pluck('jurnal_entries.ref_id')->unique()->values()->all();

            if ($paymentIds !== []) {
                Pembayaran::whereIn('id_pembayaran', $paymentIds)->lockForUpdate()->get();
            }

            if (JurnalEntry::where('ref_type', self::REF_TYPE)->where('ref_id', $refId)->exists()) {
                return ['ref_id' => $refId, 'amount' => 0, 'already_exists' => true];
            }

            $assetCode = $source === 'cash'
                ? app(AccountingAccountResolver::class)->cash()
                : app(AccountingAccountResolver::class)->bank();

            $payable = $this->currentPayable($doctorId, $period, $utangCode);
            if ($payable <= 0) {
                throw new RuntimeException('Tidak ada fee dokter yang dapat dicairkan pada periode tersebut.');
            }

            $doctor = Dokter::with('user')->whereKey($doctorId)->first();
            $doctorName = $doctor?->user?->name ?? 'Dokter';
            $keterangan = 'Pencairan honor dokter '.$doctorName.' ('.$doctorId.') periode '.$period->format('m/Y');
            if ($note) {
                $keterangan .= ' - '.$note;
            }

            $entries = [
                $this->makeEntry(['tgl_jurnal' => now(), 'ref_type' => self::REF_TYPE, 'ref_id' => $refId, 'keterangan' => $keterangan, 'kode_akun' => $utangCode, 'posisi_dr_cr' => 'D', 'nominal' => $payable, 'assignment' => $assignment]),
                $this->makeEntry(['tgl_jurnal' => now(), 'ref_type' => self::REF_TYPE, 'ref_id' => $refId, 'keterangan' => $keterangan, 'kode_akun' => $assetCode, 'posisi_dr_cr' => 'K', 'nominal' => $payable, 'assignment' => $assignment]),
            ];

            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return ['ref_id' => $refId, 'amount' => $payable, 'outstanding_before' => $payable, 'period' => $period->format('Y-m')];
        });
    }

    public function currentPayableForPeriod(string $doctorId, int $year, int $month): int
    {
        return $this->currentPayable($doctorId, $this->period($year, $month), $this->resolveCoaByName(self::COA_UTANG_JASA_DOKTER_NAME));
    }

    private function currentPayable(string $doctorId, Carbon $period, string $utangCode): int
    {
        $start = $period->copy()->startOfMonth()->toDateString();
        $end = $period->copy()->endOfMonth()->toDateString();
        $owed = (int) JurnalEntry::query()
            ->join('pembayarans', function ($join) {
                $join->on('pembayarans.id_pembayaran', '=', 'jurnal_entries.ref_id')->where('jurnal_entries.ref_type', '=', 'payment');
            })
            ->join('transaksi_penjualans', 'transaksi_penjualans.id_transaksi', '=', 'pembayarans.id_transaksi')
            ->where('jurnal_entries.kode_akun', $utangCode)->where('jurnal_entries.posisi_dr_cr', 'K')
            ->where('transaksi_penjualans.id_dokter', $doctorId)->whereBetween('jurnal_entries.tgl_jurnal', [$start, $end])
            ->sum('jurnal_entries.nominal');
        $paid = (int) JurnalEntry::query()->where('ref_type', self::REF_TYPE)->where('kode_akun', $utangCode)
            ->where('posisi_dr_cr', 'D')->where('assignment', $this->doctorAssignment($doctorId, $period))->sum('nominal');
        return max($owed - $paid, 0);
    }

    private function period(int $year, int $month): Carbon
    {
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            throw new RuntimeException('Periode honor dokter tidak valid.');
        }
        return Carbon::createMidnightDate($year, $month, 1);
    }

    private function buildRefId(string $doctorId, Carbon $period): string
    {
        return 'PAYFEE-'.$period->format('Ym').'-'.strtoupper(substr(sha1($doctorId.'|'.$period->format('Y-m')), 0, 10));
    }

    private function doctorAssignment(string $doctorId, Carbon $period): string
    {
        return 'doctor_id:'.$doctorId.'|period:'.$period->format('Y-m');
    }

    private function resolveCoaByName(string $name): string
    {
        static $cache = [];
        if (isset($cache[$name])) return $cache[$name];
        $found = Coa::where('nama_akun', $name)->firstOrFail();
        return $cache[$name] = $found->kode_akun;
    }

    private function makeEntry(array $data): array
    {
        $now = now();
        return ['tgl_jurnal' => Carbon::parse($data['tgl_jurnal'])->toDateString(), 'ref_type' => $data['ref_type'], 'ref_id' => $data['ref_id'], 'keterangan' => $data['keterangan'] ?? null, 'kode_akun' => $data['kode_akun'], 'posisi_dr_cr' => $data['posisi_dr_cr'], 'nominal' => $data['nominal'], 'assignment' => $data['assignment'] ?? null, 'created_at' => $now, 'updated_at' => $now];
    }

    private function ensureBalanced(array $entries): void
    {
        $debit = collect($entries)->where('posisi_dr_cr', 'D')->sum('nominal');
        $credit = collect($entries)->where('posisi_dr_cr', 'K')->sum('nominal');
        if ($debit !== $credit) throw new RuntimeException('Jurnal tidak balance.');
    }
}
