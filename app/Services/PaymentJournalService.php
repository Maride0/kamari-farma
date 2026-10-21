<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentJournalService
{
    private const REF_PAYMENT = 'payment';

    private const REF_QRIS_PAYOUT = 'qris_payout';

    private const COA_PENJUALAN_OBAT_NAME = 'Penjualan Obat';

    private const COA_DOCTOR_LIABILITY_NAME = 'Utang Jasa Dokter';

    private const COA_DISCOUNT_NAMES = [
        'Potongan Penjualan',
        'Diskon Penjualan',
    ];

    /** The seeded consultation service item used by the existing RME/POS flow. */
    private const CONSULTATION_ITEM_ID = 'JSA001';

    public function postCustomerPayment(Pembayaran $pembayaran)
    {
        $refType = self::REF_PAYMENT;
        $refId = $pembayaran->id_pembayaran;

        if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
            return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
        }

        return DB::transaction(function () use ($pembayaran, $refType, $refId) {
            // Serialize all cash handlers for this payment. The payment reference
            // is the existing application-level idempotency key; no schema change
            // is needed for this bounded phase.
            $pembayaran = $this->lockCustomerPayment($refId);

            if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
                return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
            }

            $trx = $pembayaran->transaksiPenjualan;
            if (! $trx) {
                throw new RuntimeException('Transaksi penjualan tidak ditemukan untuk pembayaran.');
            }

            if ($pembayaran->metode_pembayaran !== 'cash' || $pembayaran->status_pembayaran !== 'paid_by_customer') {
                throw new RuntimeException('Jurnal pembayaran tunai hanya dapat dibuat setelah pembayaran berhasil dikonfirmasi.');
            }

            $amount = $this->normalizeAmount($pembayaran->gross_amount);
            if ($amount <= 0) {
                throw new RuntimeException('Nilai pembayaran tidak valid.');
            }

            $entries = $this->paymentEntries($pembayaran, $trx, [
                [
                    'account' => app(AccountingAccountResolver::class)->cash(),
                    'amount' => $amount,
                    'label' => 'Kas',
                ],
            ]);
            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->orderBy('id')
                ->get();
        });
    }

    public function postQrisSettlement(Pembayaran $pembayaran)
    {
        $refType = self::REF_PAYMENT;
        $refId = $pembayaran->id_pembayaran;

        if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
            return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
        }

        return DB::transaction(function () use ($refType, $refId) {
            $pembayaran = $this->lockCustomerPayment($refId);

            if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
                return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
            }

            if ($pembayaran->metode_pembayaran !== 'qris'
                || ! in_array($pembayaran->status_pembayaran, ['paid_by_customer', 'settled_to_bank'], true)) {
                throw new RuntimeException('Jurnal QRIS hanya dapat dibuat setelah pembayaran customer berhasil.');
            }

            $gross = $this->normalizeAmount($pembayaran->gross_amount);
            $mdr = $this->normalizeAmount($pembayaran->mdr_amount ?? $pembayaran->fee_mdr);
            $net = $this->normalizeAmount($pembayaran->net_amount);
            if ($gross <= 0 || $mdr < 0 || $net < 0 || $net + $mdr !== $gross) {
                throw new RuntimeException('Nilai gross, MDR, dan net QRIS tidak konsisten.');
            }

            $trx = $pembayaran->transaksiPenjualan;
            if (! $trx) {
                throw new RuntimeException('Transaksi penjualan tidak ditemukan untuk pembayaran QRIS.');
            }

            $entries = $this->paymentEntries($pembayaran, $trx, [
                [
                    'account' => app(AccountingAccountResolver::class)->qrisSettlement(),
                    'amount' => $net,
                    'label' => 'Dana QRIS dalam Settlement',
                ],
                [
                    'account' => app(AccountingAccountResolver::class)->mdrExpense(),
                    'amount' => $mdr,
                    'label' => 'Beban MDR QRIS',
                ],
            ]);
            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->orderBy('id')
                ->get();
        });
    }

    /**
     * Post the transfer of already-paid QRIS funds from clearing to bank.
     *
     * This event moves an asset only. It must never recreate customer revenue,
     * MDR, discount, or doctor-liability lines.
     */
    public function postQrisPayout(Pembayaran $pembayaran, ?Carbon $payoutAt = null)
    {
        $refType = self::REF_QRIS_PAYOUT;
        $refId = $pembayaran->id_pembayaran;
        $payoutAt ??= now();

        if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
            return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
        }

        return DB::transaction(function () use ($refType, $refId, $payoutAt) {
            $pembayaran = Pembayaran::whereKey($refId)->lockForUpdate()->firstOrFail();

            if (JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->exists()) {
                return JurnalEntry::where('ref_type', $refType)->where('ref_id', $refId)->get();
            }

            if ($pembayaran->metode_pembayaran !== 'qris'
                || ! in_array($pembayaran->status_pembayaran, ['paid_by_customer', 'settled_to_bank'], true)) {
                throw new RuntimeException('Pencairan QRIS hanya dapat dilakukan setelah pembayaran customer berhasil.');
            }

            $net = $this->normalizeAmount($pembayaran->net_amount);
            if ($net <= 0) {
                throw new RuntimeException('Nilai net QRIS tidak valid untuk pencairan.');
            }

            $customerJournalExists = JurnalEntry::where('ref_type', self::REF_PAYMENT)
                ->where('ref_id', $refId)
                ->exists();
            if (! $customerJournalExists) {
                throw new RuntimeException('Jurnal pembayaran customer QRIS belum tersedia.');
            }

            $entries = [
                $this->makeEntry([
                    'tgl_jurnal' => $payoutAt,
                    'posted_at' => $payoutAt,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Pencairan QRIS ke Bank',
                    'kode_akun' => app(AccountingAccountResolver::class)->bank(),
                    'posisi_dr_cr' => 'D',
                    'nominal' => $net,
                    'assignment' => $pembayaran->order_id ?: $refId,
                ]),
                $this->makeEntry([
                    'tgl_jurnal' => $payoutAt,
                    'posted_at' => $payoutAt,
                    'ref_type' => $refType,
                    'ref_id' => $refId,
                    'keterangan' => 'Pencairan QRIS dari Settlement',
                    'kode_akun' => app(AccountingAccountResolver::class)->qrisSettlement(),
                    'posisi_dr_cr' => 'K',
                    'nominal' => $net,
                    'assignment' => $pembayaran->order_id ?: $refId,
                ]),
            ];

            $this->ensureBalanced($entries);
            JurnalEntry::insert($entries);

            return JurnalEntry::where('ref_type', $refType)
                ->where('ref_id', $refId)
                ->orderBy('id')
                ->get();
        });
    }

    /**
     * Build the balanced journal for a confirmed customer payment.
     *
     * Revenue lines use the gross detail values while the transaction discount
     * is shown separately as contra-revenue. The consultation item is the only
     * item eligible for the 40/60 facility/doctor allocation.
     */
    private function lockCustomerPayment(string $refId): Pembayaran
    {
        $transactionId = Pembayaran::whereKey($refId)->value('id_transaksi');
        $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($transactionId);
        $payment = Pembayaran::whereKey($refId)->lockForUpdate()->firstOrFail();
        app(PaymentService::class)->assertRacikanPaymentReady($trx);
        $trx->load(['detailTransaksis.item', 'detailTransaksis.akunPendapatan']);
        $payment->setRelation('transaksiPenjualan', $trx);
        return $payment;
    }

    private function paymentEntries(Pembayaran $pembayaran, TransaksiPenjualan $trx, array $debits): array
    {
        $details = $trx->detailTransaksis;
        if ($details->isEmpty()) {
            throw new RuntimeException('Tidak ada detail transaksi untuk pembayaran.');
        }

        $totals = app(TransactionTotalService::class)->calculate($trx);
        $postedAt = $pembayaran->tgl_pembayaran ?: now();
        $refType = self::REF_PAYMENT;
        $refId = $pembayaran->id_pembayaran;
        $assignment = $trx->no_transaksi;
        $entries = [];
        $otherGross = [];

        $medicineGross = 0;
        $consultationGross = 0;
        $totalGross = 0;

        foreach ($details as $detail) {
            $gross = (int) ($detail->subtotal ?? ((int) $detail->qty * (int) $detail->harga_satuan));
            if ($gross <= 0) {
                continue;
            }

            $totalGross += $gross;

            $itemType = $detail->rme_layanan_material_id !== null || $detail->racikan_component_type !== null
                ? ($detail->item_type_snapshot ?? $detail->item?->tipe_item)
                : $detail->item?->tipe_item;
            if ($itemType === 'obat') {
                $medicineGross += $gross;
                continue;
            }

            // JSA001 is the existing seeded consultation identifier used by
            // KasirPosController::resolveJasaItem(). Other service items do not
            // inherit the doctor's 60% allocation.
            if ((string) $detail->id_item === self::CONSULTATION_ITEM_ID) {
                $consultationGross += $gross;
                continue;
            }

            $account = $detail->kode_akun_pendapatan ?: $detail->item?->kode_akun_pendapatan;
            if (! $account || ! Coa::whereKey($account)->exists()) {
                throw new RuntimeException('Akun pendapatan detail transaksi tidak ditemukan.');
            }
            $otherGross[$account] = ($otherGross[$account] ?? 0) + $gross;
        }

        $discountTotal = min(max((int) $totals['diskon'], 0), $totalGross);
        $discountMedicine = $totalGross > 0
            ? intdiv($discountTotal * $medicineGross, $totalGross)
            : 0;
        $discountConsultation = $totalGross > 0
            ? intdiv($discountTotal * $consultationGross, $totalGross)
            : 0;
        $discountOtherTotal = $totalGross > 0
            ? intdiv($discountTotal * array_sum($otherGross), $totalGross)
            : 0;
        $discountRemainder = $discountTotal - $discountMedicine - $discountConsultation - $discountOtherTotal;
        if ($discountRemainder > 0) {
            if ($otherGross !== []) {
                $discountOtherTotal += $discountRemainder;
            } elseif ($consultationGross > 0) {
                $discountConsultation += $discountRemainder;
            } else {
                $discountMedicine += $discountRemainder;
            }
        }

        $discountAllocations = [];
        if ($otherGross !== [] && $discountOtherTotal > 0) {
            $allocated = 0;
            $lastAccount = array_key_last($otherGross);
            foreach ($otherGross as $account => $gross) {
                $allocation = $account === $lastAccount
                    ? $discountOtherTotal - $allocated
                    : intdiv($discountOtherTotal * $gross, array_sum($otherGross));
                $discountAllocations[$account] = max($allocation, 0);
                $allocated += $discountAllocations[$account];
            }
        }

        $credits = [];
        if ($medicineGross > 0) {
            // Keep the medicine portion gross when it has an explicit
            // contra-revenue line. The net economic medicine amount is gross
            // less the allocated contra-revenue amount.
            $credits[$this->resolveCoaByName(self::COA_PENJUALAN_OBAT_NAME)] = $medicineGross;
        }

        if ($consultationGross > 0) {
            $consultationNet = max($consultationGross - $discountConsultation, 0);
            $doctorPercent = (float) \App\Models\Setting::get('doctor_fee_percent', 60);
            $doctorPercent = max(0, min(100, $doctorPercent));
            $doctor = (int) round($consultationNet * $doctorPercent / 100);
            $facility = $consultationNet - $doctor;
            $facilityCode = app(AccountingAccountResolver::class)->consultationRevenue();
            $doctorCode = $this->resolveCoaByName(self::COA_DOCTOR_LIABILITY_NAME);
            $credits[$facilityCode] = ($credits[$facilityCode] ?? 0) + $facility;
            $credits[$doctorCode] = ($credits[$doctorCode] ?? 0) + $doctor;
        }

        foreach ($otherGross as $account => $gross) {
            // Other revenue, like medicine, stays gross: its allocated discount
            // is represented once by the explicit contra-revenue debit below.
            $credits[$account] = ($credits[$account] ?? 0) + $gross;
        }

        $discountSummary = $discountTotal > 0
            ? sprintf(
                ' (diskon global %.2f%% dialokasikan: obat %d, konsultasi %d, layanan lain %d)',
                (float) $totals['discount_percent'],
                $discountMedicine,
                $discountConsultation,
                $discountOtherTotal
            )
            : '';

        foreach ($credits as $code => $nominal) {
            if ($nominal <= 0) {
                continue;
            }
            $entries[] = $this->makeEntry([
                'tgl_jurnal' => $postedAt,
                'posted_at' => $postedAt,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'keterangan' => $this->coaName($code, 'Pendapatan'),
                'kode_akun' => $code,
                'posisi_dr_cr' => 'K',
                'nominal' => $nominal,
                'assignment' => $assignment,
            ]);
        }

        // Consultation discount is embedded in the net 40/60 split. Discount
        // allocated to medicine/other components remains an explicit contra-
        // revenue debit, keeping the journal balanced and traceable.
        $contraRevenue = $discountMedicine + array_sum($discountAllocations);
        if ($contraRevenue > 0) {
            $contraLabel = $discountMedicine > 0 && $discountConsultation === 0 && $discountAllocations === []
                ? 'Potongan Penjualan Obat'
                : 'Potongan Penjualan';
            $entries[] = $this->makeEntry([
                'tgl_jurnal' => $postedAt,
                'posted_at' => $postedAt,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'keterangan' => $contraLabel.$discountSummary,
                'kode_akun' => $this->resolveCoaByNames(self::COA_DISCOUNT_NAMES),
                'posisi_dr_cr' => 'D',
                'nominal' => $contraRevenue,
                'assignment' => $assignment,
            ]);
        }

        foreach ($debits as $debit) {
            if ((int) $debit['amount'] <= 0) {
                continue;
            }
            $entries[] = $this->makeEntry([
                'tgl_jurnal' => $postedAt,
                'posted_at' => $postedAt,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'keterangan' => $debit['label'].$discountSummary,
                'kode_akun' => $debit['account'],
                'posisi_dr_cr' => 'D',
                'nominal' => (int) $debit['amount'],
                'assignment' => $assignment,
            ]);
        }

        return $entries;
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
        foreach ($names as $name) {
            $found = Coa::where('nama_akun', $name)->first();
            if ($found) {
                return $found->kode_akun;
            }
        }

        throw new RuntimeException('Akun COA tidak ditemukan.');
    }

    private function coaName(string $code, string $fallback): string
    {
        return (string) (Coa::whereKey($code)->value('nama_akun') ?: $fallback);
    }

    private function normalizeAmount($value): int
    {
        return (int) ($value ?? 0);
    }

    private function makeEntry(array $data): array
    {
        $now = isset($data['posted_at']) ? Carbon::parse($data['posted_at']) : now();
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
