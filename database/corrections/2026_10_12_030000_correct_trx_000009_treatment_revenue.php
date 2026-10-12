<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Explicit opt-in only; deliberately excluded from automatic schema migrations.
return new class extends Migration
{
    private const TRANSACTION = 'TRX-000009';
    private const PAYMENT = 'PB261006184119VTFWYR';
    private const RME = 'RME20260922012223BEXPJZ';

    public function up(): void
    {
        DB::transaction(function () {
            $trx = DB::table('transaksi_penjualans')->where('id_transaksi', self::TRANSACTION)->lockForUpdate()->first();
            $this->verify($trx !== null, 'transaction is missing');
            $this->verify($trx->no_transaksi === self::TRANSACTION && $trx->id_rme === self::RME
                && $trx->finalized_at !== null && $trx->status_pembayaran === 'paid'
                && (int) $trx->subtotal === 251500 && (int) $trx->total === 251500 && (int) $trx->diskon === 0,
                'transaction identity, finalization, or totals differ');

            $account = DB::table('coas')->where('kode_akun', '418')->lockForUpdate()->first();
            $this->verify($account && $account->nama_akun === 'Pendapatan Tindakan Medis'
                && $account->tipe === 'pendapatan' && $account->status === 'aktif', 'account 418 is missing or invalid');

            $details = DB::table('detail_transaksis')->where('id_transaksi', self::TRANSACTION)
                ->orderBy('id_detail')->lockForUpdate()->get();
            $this->verify($details->pluck('id_detail')->map(fn ($id) => (int) $id)->all() === [27, 28, 29, 30], 'detail IDs differ');
            $expected = [
                27 => ['JSA001', 'KONSULTASI DOKTER', 200000, null, null],
                28 => ['JSA002', 'TINDAKAN: NEBULIZER', 35000, 2, 'layanan'],
                29 => ['ITM001', 'Masker Nebulizer Dewasa', 15000, 7, 'pcs'],
                30 => ['ITM004', 'Sarung Tangan Medis', 1500, 8, 'pasang'],
            ];
            $treatmentAccount = null;
            foreach ($details as $detail) {
                [$itemId, $name, $amount, $provenanceId, $unit] = $expected[$detail->id_detail];
                $material = in_array((int) $detail->id_detail, [29, 30], true);
                $this->verify($detail->id_item === $itemId && $detail->nama_item_snapshot === $name
                    && (int) $detail->qty === 1 && (int) $detail->harga_satuan === $amount
                    && (int) $detail->subtotal === $amount && $detail->satuan_snapshot === $unit
                    && $detail->source === 'manual' && $detail->eresep_item_id === null
                    && $detail->e_resep_racikan_ingredient_id === null && $detail->e_resep_racikan_id === null
                    && $detail->racikan_component_type === null, 'detail '.$detail->id_detail.' differs');
                $item = DB::table('items')->where('id_item', $itemId)->lockForUpdate()->first();
                $this->verify($item && $item->tipe_item === ($material ? 'lainnya' : 'jasa'), 'Item '.$itemId.' type differs');
                if ($material) {
                    $this->verify((int) $detail->rme_layanan_material_id === $provenanceId
                        && $detail->rme_layanan_id === null && $detail->item_type_snapshot === 'lainnya'
                        && (int) $detail->stock_factor_snapshot === 1 && $detail->billing_resolution === 'automatic',
                        'material detail provenance differs');
                    $source = DB::table('rme_layanan_materials')->where('id', $provenanceId)->lockForUpdate()->first();
                    $this->verify($source && $source->id_item === $itemId && (int) $source->rme_layanan_id === 2
                        && $source->nama_item_snapshot === $name && (float) $source->qty === 1.0
                        && $source->satuan_snapshot === $unit, 'material source '.$provenanceId.' differs');
                    $this->verify($detail->kode_akun_pendapatan === '417', 'previous material correction is missing');
                } else {
                    $this->verify(($detail->id_item === 'JSA001' ? $detail->kode_akun_pendapatan === '412' : in_array($detail->kode_akun_pendapatan, ['412', '418'], true))
                        && $detail->rme_layanan_material_id === null
                        && $detail->stock_factor_snapshot === null && $detail->item_type_snapshot === null
                        && $detail->billing_resolution === null
                        && ($provenanceId === null ? $detail->rme_layanan_id === null : (int) $detail->rme_layanan_id === $provenanceId),
                        'service detail account or provenance differs');
                    if ($detail->id_item === 'JSA002') {
                        $treatmentAccount = $detail->kode_akun_pendapatan;
                    }
                }
            }
            $service = DB::table('rme_layanans')->where('id', 2)->lockForUpdate()->first();
            $this->verify($service && $service->id_rme === self::RME && $service->id_item === 'JSA002'
                && $service->jenis_layanan === 'tindakan' && $service->nama_layanan === 'TINDAKAN: NEBULIZER'
                && $service->kode_akun_pendapatan_snapshot === '412' && (int) $service->qty === 1
                && (int) $service->tarif === 35000, 'RME treatment source differs');

            $payments = DB::table('pembayarans')->where('id_transaksi', self::TRANSACTION)->lockForUpdate()->get();
            $this->verify($payments->count() === 1, 'payment count differs');
            $payment = $payments->first();
            $this->verify($payment->id_pembayaran === self::PAYMENT && $payment->metode_pembayaran === 'qris'
                && in_array($payment->status_pembayaran, ['paid_by_customer', 'settled_to_bank'], true)
                && (int) $payment->gross_amount === 251500 && (int) $payment->net_amount === 249739
                && (int) $payment->fee_mdr === 1761 && (int) $payment->mdr_amount === 1761, 'QRIS payment differs');

            $entries = DB::table('jurnal_entries')->where('ref_type', 'payment')->where('ref_id', self::PAYMENT)
                ->orderBy('id')->lockForUpdate()->get();
            $base = $entries->filter(fn ($entry) => in_array((int) $entry->id, [39, 40, 41, 42, 43], true));
            $this->verify($base->pluck('id')->map(fn ($id) => (int) $id)->all() === [39, 40, 41, 42, 43], 'audited journal IDs differ');
            $corrected = $treatmentAccount === '418';
            $this->verify($entries->count() === ($corrected ? 6 : 5), 'payment journal count differs or correction is partial');
            $journal = [
                39 => ['412', 'K', $corrected ? 80000 : 115000, 'Pendapatan Jasa Konsultasi'],
                40 => ['212', 'K', 120000, 'Utang Jasa Dokter'],
                41 => ['417', 'K', 16500, 'Penjualan Bahan/Alat Medis'],
                42 => ['113', 'D', 249739, 'Dana QRIS dalam Settlement'],
                43 => ['521', 'D', 1761, 'Beban MDR QRIS'],
            ];
            foreach ($base as $entry) {
                [$code, $side, $amount, $description] = $journal[$entry->id];
                $this->verify($entry->kode_akun === $code && $entry->posisi_dr_cr === $side
                    && (int) $entry->nominal === $amount && $entry->assignment === self::TRANSACTION
                    && $entry->keterangan === $description && $entry->tgl_jurnal === '2026-10-06',
                    'journal '.$entry->id.' differs or correction is partial');
            }
            $this->verify(! DB::table('jurnal_entries')->where('ref_type', 'revenue')->where('ref_id', self::TRANSACTION)->exists(),
                'unexpected legacy revenue journal exists');

            // Copy the original successful-payment posting metadata, as ordinary
            // payment entries use the payment date/timestamp and assignment.
            $treatmentEntry = (array) $base->firstWhere('id', 39);
            unset($treatmentEntry['id']);
            $treatmentEntry['kode_akun'] = '418';
            $treatmentEntry['keterangan'] = 'Pendapatan Tindakan Medis';
            $treatmentEntry['nominal'] = 35000;
            if ($corrected) {
                $extra = $entries->reject(fn ($entry) => isset($journal[$entry->id]));
                $this->verify($extra->count() === 1, 'treatment credit count differs');
                $existing = (array) $extra->first();
                unset($existing['id']);
                $this->verify($existing == $treatmentEntry, 'treatment credit or posting metadata differs');
                $this->verifyBalanced($entries);
                return; // Fully corrected state only; partial corrections abort.
            }
            $this->verifyBalanced($entries);

            $changed = DB::table('detail_transaksis')->where('id_transaksi', self::TRANSACTION)
                ->where('id_detail', 28)->where('id_item', 'JSA002')->where('kode_akun_pendapatan', '412')
                ->update(['kode_akun_pendapatan' => '418']);
            $this->verify($changed === 1, 'treatment detail update count differs');
            $changed = DB::table('jurnal_entries')->where('id', 39)->where('ref_type', 'payment')
                ->where('ref_id', self::PAYMENT)->where('kode_akun', '412')->where('nominal', 115000)
                ->update(['nominal' => 80000]);
            $this->verify($changed === 1, 'consultation journal update count differs');
            DB::table('jurnal_entries')->insert($treatmentEntry);
            $after = DB::table('jurnal_entries')->where('ref_type', 'payment')->where('ref_id', self::PAYMENT)->get();
            $this->verify($after->count() === 6 && $after->where('kode_akun', '418')->count() === 1, 'treatment credit insertion count differs');
            $this->verifyBalanced($after);
        });
    }

    private function verifyBalanced(\Illuminate\Support\Collection $entries): void
    {
        $this->verify((int) $entries->where('posisi_dr_cr', 'D')->sum('nominal') === 251500
            && (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal') === 251500,
            'payment journal is not balanced at Rp251.500');
    }

    private function verify(bool $matches, string $reason): void
    {
        if (! $matches) {
            throw new RuntimeException('TRX-000009 treatment correction aborted: '.$reason.'. No correction applied.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('TRX-000009 treatment correction cannot be automatically reversed.');
    }
};
