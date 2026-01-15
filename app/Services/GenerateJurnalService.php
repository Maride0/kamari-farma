<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;
use RuntimeException;

class GenerateJurnalService
{
    private const REF_REVENUE = 'revenue';
    private const REF_PAYMENT = 'payment';
    private const REF_SETTLEMENT = 'settlement';

    // Use kode_akun because it is stable and rename-safe across chart of accounts updates.
    private const COA_AR = '1101';
    private const COA_BANK = '1110';
    private const COA_CLEARING_QRIS = '1130';
    private const COA_MDR_EXPENSE = '6105';
    private const COA_VAT_OUTPUT = '2102';

    /**
     * Post revenue recognition journal for a transaction.
     */
    public function postRevenue(TransaksiPenjualan $trx)
    {
        $refType = self::REF_REVENUE;
        $refId = $trx->id_transaksi;

        return $this->postIfNotExists($refType, $refId, function () use ($trx, $refType, $refId) {
            $details = $trx->detailTransaksis()->get();
            if ($details->isEmpty()) {
                throw new RuntimeException('Tidak ada detail transaksi untuk diposting ke jurnal.');
            }

            $totals = $this->calculateRevenueTotals($trx, $details);
            $netAllocations = $this->allocateNetAmounts($details, $totals['dpp']);

            $arCode = $this->resolveCoaCode(self::COA_AR);
            $vatCode = null;

            $totalNet = $totals['dpp'];
            $totalVat = $totals['ppn'];
            $entries = [];

            foreach ($details as $detail) {
                $netAmount = (int) ($netAllocations[$detail->id_detail] ?? 0);

                if (! $detail->kode_akun_pendapatan) {
                    throw new RuntimeException('Kode akun pendapatan wajib di detail transaksi.');
                }

                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Revenue recognition',
                    'kode_akun' => $detail->kode_akun_pendapatan,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $netAmount,
                    'assignment' => $trx->no_transaksi,
                ]);
            }

            if ($totalVat > 0) {
                $vatCode = $this->resolveCoaCode(self::COA_VAT_OUTPUT);
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'VAT output',
                    'kode_akun' => $vatCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $totalVat,
                    'assignment' => $trx->no_transaksi,
                ]);
            }

            $entries[] = $this->makeEntry([
                'tgl_jurnal' => $trx->tgl_transaksi,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'keterangan' => 'Accounts receivable',
                'kode_akun' => $arCode,
                'posisi_dr_cr' => 'D',
                'nominal' => $totals['total'],
                'assignment' => $trx->no_transaksi,
            ]);

            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->get();
        });
    }

    /**
     * Post customer payment journal.
     */
    public function postCustomerPayment(Pembayaran $pembayaran)
    {
        $refType = self::REF_PAYMENT;
        $refId = $pembayaran->id_pembayaran;

        return $this->postIfNotExists($refType, $refId, function () use ($pembayaran, $refType, $refId) {
            $trx = $pembayaran->transaksiPenjualan;
            if (! $trx) {
                throw new RuntimeException('Transaksi penjualan tidak ditemukan untuk pembayaran.');
            }

            $amount = $this->normalizeAmount($pembayaran->gross_amount);
            if ($amount <= 0) {
                throw new RuntimeException('Nilai pembayaran tidak valid.');
            }

            $arCode = $this->resolveCoaCode(self::COA_AR);
            $assignment = $trx->no_transaksi;

            if ($pembayaran->metode_pembayaran === 'qris') {
                $debitCode = $this->resolveCoaCode(self::COA_CLEARING_QRIS);
                $assignment = $pembayaran->order_id;
            } else {
                $debitCode = $this->resolveCoaCode(self::COA_BANK);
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

            return JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->get();
        });
    }

    /**
     * Post settlement journal for QRIS payments.
     */
    public function postSettlement(Pembayaran $pembayaran)
    {
        $refType = self::REF_SETTLEMENT;
        $refId = $pembayaran->id_pembayaran;

        return $this->postIfNotExists($refType, $refId, function () use ($pembayaran, $refType, $refId) {
            $grossAmount = $this->normalizeAmount($pembayaran->gross_amount);
            $feeAmount = $this->normalizeAmount($pembayaran->fee_mdr);
            $netAmount = $this->normalizeAmount($pembayaran->net_amount);

            if ($grossAmount <= 0) {
                throw new RuntimeException('Nilai settlement tidak valid.');
            }

            if ($netAmount === 0 && $grossAmount > 0) {
                $netAmount = $grossAmount - $feeAmount;
            }

            if ($netAmount + $feeAmount !== $grossAmount) {
                throw new RuntimeException('Nominal settlement tidak seimbang.');
            }

            $bankCode = $this->resolveCoaCode(self::COA_BANK);
            $clearingCode = $this->resolveCoaCode(self::COA_CLEARING_QRIS);
            $mdrCode = null;

            $entries = [
                $this->makeEntry([
                    'tgl_jurnal' => $pembayaran->tgl_pembayaran,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'QRIS settlement',
                    'kode_akun' => $bankCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $netAmount,
                    'assignment' => $pembayaran->order_id,
                ]),
            ];

            if ($feeAmount > 0) {
                $mdrCode = $this->resolveCoaCode(self::COA_MDR_EXPENSE);
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $pembayaran->tgl_pembayaran,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'MDR fee',
                    'kode_akun' => $mdrCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $feeAmount,
                    'assignment' => $pembayaran->order_id,
                ]);
            }

            $entries[] = $this->makeEntry([
                'tgl_jurnal' => $pembayaran->tgl_pembayaran,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'keterangan' => 'Clear QRIS',
                'kode_akun' => $clearingCode,
                'posisi_dr_cr' => 'K',
                'nominal' => $grossAmount,
                'assignment' => $pembayaran->order_id,
            ]);

            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->get();
        });
    }

    private function postIfNotExists(string $refType, string $refId, callable $callback)
    {
        if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
            return JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->get();
        }

        return DB::transaction(function () use ($refType, $refId, $callback) {
            if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
                return JurnalEntry::where('ref_type', $refType)
                    ->where('ref_id', $refId)
                    ->get();
            }

            return $callback();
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
        if (! $found) {
            throw new RuntimeException("COA tidak ditemukan: {$code}");
        }

        $cache[$code] = $found->kode_akun;

        return $found->kode_akun;
    }

    private function getDetailNetAmount(DetailTransaksi $detail): int
    {
        $net = data_get($detail, 'subtotal_net');
        if ($net === null) {
            $net = $detail->subtotal;
        }

        return $this->normalizeAmount($net);
    }

    private function getDetailVatAmount(DetailTransaksi $detail): int
    {
        $vat = data_get($detail, 'ppn_amount');

        return $this->normalizeAmount($vat);
    }

    private function calculateRevenueTotals(TransaksiPenjualan $trx, $details): array
    {
        $subtotal = (int) $details->sum('subtotal');
        $discountPercent = (float) ($trx->diskon ?? 0);
        $discountAmount = (int) round($subtotal * ($discountPercent / 100));
        $dpp = max($subtotal - $discountAmount, 0);

        $table = 'transaksi_penjualans';
        if (Schema::hasColumn($table, 'dpp_amount') && $trx->dpp_amount !== null) {
            $dpp = (int) $trx->dpp_amount;
        } elseif (Schema::hasColumn($table, 'subtotal_net') && $trx->subtotal_net !== null) {
            $dpp = (int) $trx->subtotal_net;
        }

        $ppn = (int) round($dpp * 0.11);
        if (Schema::hasColumn($table, 'ppn_amount') && $trx->ppn_amount !== null) {
            $ppn = (int) $trx->ppn_amount;
        } elseif (Schema::hasColumn($table, 'total_ppn') && $trx->total_ppn !== null) {
            $ppn = (int) $trx->total_ppn;
        }

        return [
            'subtotal' => $subtotal,
            'diskon' => $discountAmount,
            'dpp' => $dpp,
            'ppn' => $ppn,
            'total' => $dpp + $ppn,
        ];
    }

    private function allocateNetAmounts($details, int $dpp): array
    {
        $subtotal = (int) $details->sum('subtotal');
        $allocations = [];
        $allocated = 0;
        $lastIndex = $details->count() - 1;

        foreach ($details as $index => $detail) {
            if ($subtotal <= 0) {
                $net = 0;
            } elseif ($index === $lastIndex) {
                $net = $dpp - $allocated;
            } else {
                $share = ((int) $detail->subtotal) / $subtotal;
                $net = (int) round($share * $dpp);
            }

            $allocated += $net;
            $allocations[$detail->id_detail] = $net;
        }

        return $allocations;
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
