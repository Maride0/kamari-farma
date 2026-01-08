<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentJournalService
{
    private const REF_PAYMENT = 'payment';

    private const COA_KAS = '1100';
    private const COA_AR = '1101';
    private const COA_CLEARING_QRIS = '1130';
    private const COA_MDR_EXPENSE = '6105';

    public function postCustomerPayment(Pembayaran $pembayaran)
    {
        $refType = self::REF_PAYMENT;
        $refId = $pembayaran->id_pembayaran;

        if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
            return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
        }

        return DB::transaction(function () use ($pembayaran, $refType, $refId) {
            if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
                return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
            }

            $trx = $pembayaran->transaksiPenjualan;
            if (! $trx) {
                throw new RuntimeException('Transaksi penjualan tidak ditemukan untuk pembayaran.');
            }

            $amount = $this->normalizeAmount($pembayaran->gross_amount);
            if ($amount <= 0) {
                throw new RuntimeException('Nilai pembayaran tidak valid.');
            }

            $arCode = $this->resolveCoaCode(self::COA_AR);

            if ($pembayaran->metode_pembayaran === 'qris') {
                // QRIS masuk ke akun clearing sebelum settlement ke bank.
                $debitCode = $this->resolveCoaCode(self::COA_CLEARING_QRIS);
                $assignment = $pembayaran->order_id;
            } else {
                // Cash diterima langsung di kas.
                $debitCode = $this->resolveCoaCode(self::COA_KAS);
                $assignment = $trx->no_transaksi;
            }

            $entries = [
                $this->makeEntry([
                    'tgl_jurnal' => $pembayaran->tgl_pembayaran,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Customer payment',
                    'kode_akun' => $debitCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $amount,
                    'assignment' => $assignment,
                ]),
                $this->makeEntry([
                    'tgl_jurnal' => $pembayaran->tgl_pembayaran,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Accounts receivable',
                    'kode_akun' => $arCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $amount,
                    'assignment' => $assignment,
                ]),
            ];

            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
        });
    }

    public function postQrisSettlement(Pembayaran $pembayaran)
    {
        $refType = self::REF_PAYMENT;
        $refId = $pembayaran->id_pembayaran;

        return DB::transaction(function () use ($pembayaran, $refType, $refId) {
            $trx = $pembayaran->transaksiPenjualan;
            if (! $trx) {
                throw new RuntimeException('Transaksi penjualan tidak ditemukan untuk pembayaran.');
            }

            $grossAmount = $this->normalizeAmount($pembayaran->gross_amount);
            if ($grossAmount <= 0) {
                throw new RuntimeException('Nilai pembayaran tidak valid.');
            }

            $mdrAmount = $this->normalizeAmount($pembayaran->mdr_amount ?? $pembayaran->fee_mdr);
            if ($mdrAmount < 0 || $mdrAmount > $grossAmount) {
                throw new RuntimeException('Nilai MDR tidak valid.');
            }

            $assignment = $pembayaran->order_id ?? $trx->no_transaksi;
            $journalDate = $pembayaran->settled_at ?? $pembayaran->tgl_pembayaran ?? now();

            $clearingCode = $this->resolveCoaCode(self::COA_CLEARING_QRIS);
            $arCode = $this->resolveCoaCode(self::COA_AR);
            $mdrCode = $this->resolveCoaCode(self::COA_MDR_EXPENSE);

            $existing = JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->lockForUpdate()
                ->get();

            $hasSettlement = $existing
                ->where('kode_akun', $clearingCode)
                ->where('posisi_dr_cr', 'D')
                ->isNotEmpty()
                && $existing->where('kode_akun', $arCode)
                    ->where('posisi_dr_cr', 'K')
                    ->isNotEmpty();
            $hasMdrExpense = $existing
                ->where('kode_akun', $mdrCode)
                ->where('posisi_dr_cr', 'D')
                ->isNotEmpty();

            $hasMdrClearing = $existing
                ->where('kode_akun', $clearingCode)
                ->where('posisi_dr_cr', 'K')
                ->isNotEmpty();

            $hasMdr = $hasMdrExpense && $hasMdrClearing;

            $entries = [];

            // Idempotency: insert settlement lines only if they do not exist yet.
            if (! $hasSettlement) {
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $journalDate,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'QRIS payment clearing',
                    'kode_akun' => $clearingCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $grossAmount,
                    'assignment' => $assignment,
                ]);
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $journalDate,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Accounts receivable',
                    'kode_akun' => $arCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $grossAmount,
                    'assignment' => $assignment,
                ]);
            }

            // Idempotency: if settlement exists but MDR lines are missing, append only MDR lines.
            if ($mdrAmount > 0 && ! $hasMdr) {
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $journalDate,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'MDR expense',
                    'kode_akun' => $mdrCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $mdrAmount,
                    'assignment' => $assignment,
                ]);
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $journalDate,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'MDR clearing',
                    'kode_akun' => $clearingCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $mdrAmount,
                    'assignment' => $assignment,
                ]);
            }

            if ($entries !== []) {
                $this->ensureBalanced($entries);
                JurnalEntry::insert($entries);
            }

            return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
        });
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

    private function resolveCoaCode(string $code): string
    {
        static $cache = [];

        if (isset($cache[$code])) {
            return $cache[$code];
        }

        $found = Coa::where('kode_akun', $code)->firstOrFail();
        $cache[$code] = $found->kode_akun;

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
}
