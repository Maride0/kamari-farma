<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\JurnalEntry;
use App\Models\Setting;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use RuntimeException;

class GenerateJurnalService
{
    private const REF_REVENUE = 'revenue';
    private const REF_PAYMENT = 'payment';
    private const REF_DOCTOR_FEE = 'doctor_fee';

    private const COA_KAS_BANK_NAME = 'Kas / Bank';
    private const COA_PENJUALAN_OBAT_NAME = 'Penjualan Obat';
    private const COA_PPN_KELUARAN_NAME = 'PPN Keluaran';
    private const COA_POTONGAN_PENJUALAN_NAMES = [
        'Potongan Penjualan',
        'Diskon Penjualan',
    ];
    private const COA_PENDAPATAN_JASA_APOTEK_NAMES = [
        'Pendapatan Jasa Dokter',
    ];
    private const COA_UTANG_JASA_DOKTER_NAME = 'Utang Jasa Dokter';
    private const COA_BEBAN_KOMISI_DOKTER_NAME = 'Beban Komisi Dokter';

    /**
     * Post revenue recognition journal for a transaction.
     */
    public function postRevenue(TransaksiPenjualan $trx)
    {
        $refType = self::REF_REVENUE;
        $refId = $trx->id_transaksi;

        return $this->postIfNotExists($refType, $refId, function () use ($trx, $refType, $refId) {
            $trx->loadMissing('dokter');
            $details = $trx->detailTransaksis()->with(['item', 'akunPendapatan'])->get();
            if ($details->isEmpty()) {
                throw new RuntimeException('Tidak ada detail transaksi untuk diposting ke jurnal.');
            }

            $totals = $this->calculateRevenueTotals($trx, $details);

            $kasBankCode = $this->resolveCoaByName(self::COA_KAS_BANK_NAME);
            $penjualanObatCode = $this->resolveCoaByName(self::COA_PENJUALAN_OBAT_NAME);
            $ppnCode = $this->resolveCoaByName(self::COA_PPN_KELUARAN_NAME);
            $potonganPenjualanCode = $this->resolveCoaByNames(self::COA_POTONGAN_PENJUALAN_NAMES);
            $pendapatanJasaApotekCode = $this->resolveCoaByNames(self::COA_PENDAPATAN_JASA_APOTEK_NAMES);
            $utangJasaDokterCode = $this->resolveCoaByName(self::COA_UTANG_JASA_DOKTER_NAME);
            $bebanKomisiDokterCode = $this->resolveCoaByName(self::COA_BEBAN_KOMISI_DOKTER_NAME);

            $entries = [];

            if ($totals['subtotal_obat'] > 0) {
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Penjualan Obat',
                    'kode_akun' => $penjualanObatCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $totals['subtotal_obat'],
                    'assignment' => $trx->no_transaksi,
                ]);
            }

            $grossJasa = $totals['subtotal_jasa_apotek'] + $totals['subtotal_jasa_dokter'];
            if ($grossJasa > 0) {
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Pendapatan Jasa Dokter',
                    'kode_akun' => $pendapatanJasaApotekCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $grossJasa,
                    'assignment' => $trx->no_transaksi,
                ]);
            }

            if ($totals['dpp_jasa_dokter'] > 0) {
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Utang Jasa Dokter',
                    'kode_akun' => $utangJasaDokterCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $totals['dpp_jasa_dokter'],
                    'assignment' => $trx->no_transaksi,
                ]);

                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Beban Komisi Dokter',
                    'kode_akun' => $bebanKomisiDokterCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $totals['dpp_jasa_dokter'],
                    'assignment' => $trx->no_transaksi,
                ]);
            }

            if ($totals['ppn'] > 0) {
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'PPN Keluaran',
                    'kode_akun' => $ppnCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $totals['ppn'],
                    'assignment' => $trx->no_transaksi,
                ]);
            }

            if ($totals['diskon'] > 0) {
                $entries[] = $this->makeEntry([
                    'tgl_jurnal' => $trx->tgl_transaksi,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Potongan Penjualan',
                    'kode_akun' => $potonganPenjualanCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $totals['diskon'],
                    'assignment' => $trx->no_transaksi,
                ]);
            }

            $entries[] = $this->makeEntry([
                'tgl_jurnal' => $trx->tgl_transaksi,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'keterangan' => 'Kas / Bank',
                'kode_akun' => $kasBankCode,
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

            return collect();
        });
    }

    public function postDoctorFeePayment(TransaksiPenjualan $trx, int $amount)
    {
        $refType = self::REF_DOCTOR_FEE;
        $refId = $trx->id_transaksi;

        return $this->postIfNotExists($refType, $refId, function () use ($trx, $amount, $refType, $refId) {
            if ($amount <= 0) {
                throw new RuntimeException('Nilai pembayaran jasa dokter tidak valid.');
            }

            $kasBankCode = $this->resolveCoaByName(self::COA_KAS_BANK_NAME);
            $utangDokterCode = $this->resolveCoaByName(self::COA_UTANG_JASA_DOKTER_NAME);

            $entries = [
                $this->makeEntry([
                    'tgl_jurnal' => now(),
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Pembayaran Jasa Dokter',
                    'kode_akun' => $utangDokterCode,
                    'posisi_dr_cr' => 'D',
                    'nominal' => $amount,
                    'assignment' => $trx->no_transaksi,
                ]),
                $this->makeEntry([
                    'tgl_jurnal' => now(),
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Pembayaran Jasa Dokter',
                    'kode_akun' => $kasBankCode,
                    'posisi_dr_cr' => 'K',
                    'nominal' => $amount,
                    'assignment' => $trx->no_transaksi,
                ]),
            ];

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

    private function resolveCoaByNames(array $names): string
    {
        static $cache = [];
        foreach ($names as $name) {
            $key = (string) $name;
            if (isset($cache[$key])) {
                return $cache[$key];
            }

            $found = Coa::where('nama_akun', $key)->first();
            if ($found) {
                $cache[$key] = $found->kode_akun;
                return $found->kode_akun;
            }
        }

        $label = implode(' / ', $names);
        throw new RuntimeException("COA '{$label}' belum ada. Jalankan php artisan db:seed --class=CoaSeeder");
    }

    private function calculateRevenueTotals(TransaksiPenjualan $trx, $details): array
    {
        $subtotal = (int) $details->sum('subtotal');
        $discountPercent = (float) ($trx->diskon ?? 0);
        $discountAmount = (int) round($subtotal * ($discountPercent / 100));
        $dpp = max($subtotal - $discountAmount, 0);

        $subtotalObat = 0;
        $subtotalJasaApotek = 0;
        $subtotalJasaDokter = 0;

        foreach ($details as $detail) {
            $akunName = $detail->akunPendapatan?->nama_akun;
            $itemType = $detail->item?->tipe_item;
            $lineSubtotal = (int) $detail->subtotal;

            if ($akunName === self::COA_PENJUALAN_OBAT_NAME || $itemType === 'obat') {
                $subtotalObat += $lineSubtotal;
            } elseif ($akunName && in_array($akunName, self::COA_PENDAPATAN_JASA_APOTEK_NAMES, true)) {
                $subtotalJasaApotek += $lineSubtotal;
            } elseif ($akunName === self::COA_UTANG_JASA_DOKTER_NAME) {
                $subtotalJasaDokter += $lineSubtotal;
            } elseif ($itemType === 'jasa') {
                $subtotalJasaApotek += $lineSubtotal;
            }
        }

        $dppObat = $this->allocateAmount($subtotalObat, $subtotal, $dpp);
        $dppJasa = max($dpp - $dppObat, 0);
        $subtotalJasaTotal = $subtotalJasaApotek + $subtotalJasaDokter;
        $dppJasaApotek = $subtotalJasaTotal > 0
            ? $this->allocateAmount($subtotalJasaApotek, $subtotalJasaTotal, $dppJasa)
            : 0;
        $dppJasaDokter = max($dppJasa - $dppJasaApotek, 0);

        if ($trx->id_dokter && $dppJasa > 0) {
            $doctorShare = (int) round($dppJasa * $this->resolveDoctorFeePercent($trx));
            $doctorShare = max(min($doctorShare, $dppJasa), 0);
            $dppJasaDokter = $doctorShare;
            $dppJasaApotek = max($dppJasa - $doctorShare, 0);
        }

        $ppn = (int) round($dppObat * 0.11);

        return [
            'subtotal' => $subtotal,
            'subtotal_obat' => $subtotalObat,
            'subtotal_jasa_apotek' => $subtotalJasaApotek,
            'subtotal_jasa_dokter' => $subtotalJasaDokter,
            'diskon' => $discountAmount,
            'dpp' => $dpp,
            'dpp_obat' => $dppObat,
            'dpp_jasa_apotek' => $dppJasaApotek,
            'dpp_jasa_dokter' => $dppJasaDokter,
            'ppn' => $ppn,
            'total' => $dpp + $ppn,
        ];
    }

    private function resolveDoctorFeePercent(TransaksiPenjualan $trx): float
    {
        $default = (float) Setting::get('doctor_fee_percent', 50);
        $percent = $default / 100;
        if ($trx->relationLoaded('dokter') && $trx->dokter && isset($trx->dokter->persentase_fee)) {
            $value = (float) $trx->dokter->persentase_fee;
            if ($value > 0) {
                $percent = $value / 100;
            }
        }

        return max(min($percent, 1), 0);
    }

    private function allocateAmount(int $part, int $total, int $target): int
    {
        if ($total <= 0 || $target <= 0 || $part <= 0) {
            return 0;
        }

        return (int) round(($part / $total) * $target);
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
