<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DoctorFeeSettlementService
{
    private const REF_TYPE = 'doctor_fee_settlement';

    private const COA_UTANG_JASA_DOKTER_NAME = 'Utang Jasa Dokter';
    private const COA_KAS_BANK_NAME = 'Kas / Bank';

    public function settle(string $doctorId, int $amount, ?string $from, ?string $to, ?string $note = null): array
    {
        $amount = $this->normalizeAmount($amount);
        if ($amount <= 0) {
            throw new RuntimeException('Nilai pencairan fee dokter tidak valid.');
        }

        $today = now();
        $refId = $this->buildRefId($doctorId, $amount, $from, $to, $today);

        return DB::transaction(function () use ($doctorId, $amount, $from, $to, $note, $refId, $today) {
            if (JurnalEntry::where('ref_type', self::REF_TYPE)->where('ref_id', $refId)->exists()) {
                return [
                    'ref_id' => $refId,
                    'amount' => $amount,
                    'already_exists' => true,
                ];
            }

            $trxQuery = TransaksiPenjualan::query()->where('id_dokter', $doctorId);
            if ($from) {
                $trxQuery->where('tgl_transaksi', '>=', Carbon::parse($from)->toDateString());
            }
            if ($to) {
                $trxQuery->where('tgl_transaksi', '<=', Carbon::parse($to)->toDateString());
            }

            $trxIds = $trxQuery->lockForUpdate()->pluck('id_transaksi')->all();

            $utangCode = $this->resolveCoaByName(self::COA_UTANG_JASA_DOKTER_NAME);

            $owed = $trxIds === []
                ? 0
                : (int) JurnalEntry::query()
                    ->where('ref_type', 'revenue')
                    ->whereIn('ref_id', $trxIds)
                    ->where('kode_akun', $utangCode)
                    ->where('posisi_dr_cr', 'K')
                    ->sum('nominal');

            $paidFromTransactions = $trxIds === []
                ? 0
                : (int) JurnalEntry::query()
                    ->where('ref_type', 'doctor_fee')
                    ->whereIn('ref_id', $trxIds)
                    ->where('kode_akun', $utangCode)
                    ->where('posisi_dr_cr', 'D')
                    ->when($from, function ($query) use ($from) {
                        $query->where('tgl_jurnal', '>=', Carbon::parse($from)->toDateString());
                    })
                    ->when($to, function ($query) use ($to) {
                        $query->where('tgl_jurnal', '<=', Carbon::parse($to)->toDateString());
                    })
                    ->sum('nominal');

            $paidFromSettlement = (int) JurnalEntry::query()
                ->where('ref_type', self::REF_TYPE)
                ->where('kode_akun', $utangCode)
                ->where('posisi_dr_cr', 'D')
                ->where('assignment', $this->doctorAssignment($doctorId))
                ->when($from, function ($query) use ($from) {
                    $query->where('tgl_jurnal', '>=', Carbon::parse($from)->toDateString());
                })
                ->when($to, function ($query) use ($to) {
                    $query->where('tgl_jurnal', '<=', Carbon::parse($to)->toDateString());
                })
                ->sum('nominal');

            $outstanding = max($owed - $paidFromTransactions - $paidFromSettlement, 0);
            if ($outstanding <= 0) {
                throw new RuntimeException('Tidak ada fee dokter yang bisa dicairkan pada periode ini.');
            }
            if ($amount > $outstanding) {
                throw new RuntimeException('Nilai pencairan melebihi sisa fee dokter.');
            }

            $doctor = Dokter::with('user')->whereKey($doctorId)->first();
            $doctorName = $doctor?->user?->name ?? 'Dokter';
            $periodLabel = $this->formatPeriodLabel($from, $to);
            $keterangan = 'Pencairan fee dokter '.$doctorName.' ('.$doctorId.') periode '.$periodLabel;
            if ($note) {
                $keterangan .= ' - '.$note;
            }

            $kasBankCode = $this->resolveCoaByName(self::COA_KAS_BANK_NAME);

            $entries = [
                $this->makeEntry([
                    'tgl_jurnal' => $today,
                    'ref_type' => self::REF_TYPE,
                    'ref_id' => $refId,
                    'keterangan' => $keterangan,
                    'kode_akun' => $utangCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $amount,
                    'assignment' => $this->doctorAssignment($doctorId),
                ]),
                $this->makeEntry([
                    'tgl_jurnal' => $today,
                    'ref_type' => self::REF_TYPE,
                    'ref_id' => $refId,
                    'keterangan' => $keterangan,
                    'kode_akun' => $kasBankCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $amount,
                    'assignment' => $this->doctorAssignment($doctorId),
                ]),
            ];

            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return [
                'ref_id' => $refId,
                'amount' => $amount,
                'outstanding_before' => $outstanding,
            ];
        });
    }

    private function buildRefId(string $doctorId, int $amount, ?string $from, ?string $to, Carbon $today): string
    {
        $payload = implode('|', [
            $doctorId,
            $from ?? '',
            $to ?? '',
            $amount,
            $today->toDateString(),
        ]);

        $hash = strtoupper(substr(sha1($payload), 0, 6));

        return 'PAYFEE-'.$today->format('Ymd').'-'.$hash;
    }

    private function doctorAssignment(string $doctorId): string
    {
        return 'doctor_id:'.$doctorId;
    }

    private function formatPeriodLabel(?string $from, ?string $to): string
    {
        if ($from && $to) {
            return Carbon::parse($from)->format('d/m/Y').' - '.Carbon::parse($to)->format('d/m/Y');
        }
        if ($from) {
            return Carbon::parse($from)->format('d/m/Y').' - Sekarang';
        }
        if ($to) {
            return 'Sampai '.Carbon::parse($to)->format('d/m/Y');
        }

        return 'Semua Periode';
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

    private function normalizeAmount($value): int
    {
        return (int) ($value ?? 0);
    }

    private function makeEntry(array $data): array
    {
        $now = now();
        $tglJurnal = $data['tgl_jurnal']
            ? Carbon::parse($data['tgl_jurnal'])->toDateString()
            : $now->toDateString();

        return [
            'tgl_jurnal' => $tglJurnal,
            'ref_type' => $data['ref_type'],
            'ref_id' => $data['ref_id'],
            'keterangan' => $data['keterangan'] ?? null,
            'kode_akun' => $data['kode_akun'],
            'posisi_dr_cr' => $data['posisi_dr_cr'],
            'nominal' => $data['nominal'],
            'assignment' => $data['assignment'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function ensureBalanced(array $entries): void
    {
        $debit = 0;
        $credit = 0;

        foreach ($entries as $entry) {
            if ($entry['posisi_dr_cr'] === 'D') {
                $debit += $entry['nominal'];
            } else {
                $credit += $entry['nominal'];
            }
        }

        if ($debit !== $credit) {
            throw new RuntimeException('Jurnal tidak balance.');
        }
    }
}
