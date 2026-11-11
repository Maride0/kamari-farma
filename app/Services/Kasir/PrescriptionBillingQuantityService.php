<?php

namespace App\Services\Kasir;

use App\Models\DetailTransaksi;
use App\Models\EResepItem;
use App\Models\Kasir;
use App\Models\Pembayaran;
use App\Models\PosBillingExclusion;
use App\Models\PosPrescriptionBillingQuantity;
use App\Models\TransaksiPenjualan;
use App\Services\ClinicalSaleClaimService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Intentional billing quantities only; never writes the clinical prescription. */
class PrescriptionBillingQuantityService
{
    public function excluded(TransaksiPenjualan $trx, int $sourceId): bool
    {
        return $trx->billingExclusions()->where('source_type', PosBillingExclusion::PRESCRIPTION_ITEM)
            ->where('source_id', (string) $sourceId)->exists();
    }

    public function ordinary(DetailTransaksi $detail, TransaksiPenjualan $trx): bool
    {
        return $detail->source === 'eresep' && $detail->eresep_item_id !== null
            && $detail->racikan_component_type === null && $detail->e_resep_racikan_id === null
            && $detail->e_resep_racikan_ingredient_id === null && $detail->rme_layanan_id === null
            && $detail->rme_layanan_material_id === null
            && $detail->eResepItem?->id_eresep === $trx->id_eresep
            && $detail->eResepItem?->id_item === $detail->id_item
            && $detail->eResepItem?->eresep?->status_eresep === 'final'
            && $detail->item?->tipe_item === 'obat';
    }

    public function assertCashier(TransaksiPenjualan $trx, Kasir $cashier): void
    {
        if ($trx->id_kasir !== $cashier->id_kasir) {
            throw new RuntimeException('Transaksi ini bukan milik kasir yang sedang masuk.');
        }
    }

    /** Frozen override takes precedence; ordinary full import retains legacy compatibility. */
    public function resolve(TransaksiPenjualan $trx, EResepItem $source): array
    {
        $override = PosPrescriptionBillingQuantity::where('id_transaksi', $trx->id_transaksi)
            ->where('eresep_item_id', $source->id)->first();
        if ($override) {
            if ($override->billed_qty < 1 || $override->billed_qty > $source->qty
                || $override->stock_factor_snapshot < 1 || trim($override->satuan_snapshot) === '') {
                throw new RuntimeException('Resolusi jumlah tagihan resep tidak valid.');
            }

            return ['qty' => $override->billed_qty, 'unit' => $override->satuan_snapshot,
                'factor_to_base' => $override->stock_factor_snapshot, 'unit_price' => $override->harga_satuan,
                'account' => $override->kode_akun_pendapatan, 'frozen' => true];
        }
        if (! $source->item) {
            throw new RuntimeException("Item resep {$source->id_item} tidak ditemukan.");
        }
        $info = app(PosCartService::class)->prescriptionUnitInfo($source->item, $source->satuan_snapshot);

        return $info + ['qty' => max((int) $source->qty, 1), 'account' => $source->item->kode_akun_pendapatan, 'frozen' => false];
    }

    /** Establish a trustworthy conversion once, then retain its billing snapshots. */
    private function snapshot(TransaksiPenjualan $trx, EResepItem $source, ?DetailTransaksi $detail): array
    {
        $existing = PosPrescriptionBillingQuantity::where('id_transaksi', $trx->id_transaksi)
            ->where('eresep_item_id', $source->id)->exists();
        if ($existing) {
            return $this->resolve($trx, $source);
        }
        $item = $source->item;
        if (! $item || $item->tipe_item !== 'obat' || ! $item->is_active) {
            throw new RuntimeException('Jumlah tagihan hanya dapat diubah untuk obat resep aktif.');
        }
        $info = $this->resolve($trx, $source);
        $units = $item->itemUnits()->with('satuan')->get();
        $matches = $units->filter(fn ($unit) => strtolower((string) $unit->satuan?->kode) === strtolower($info['unit']));
        if ($units->where('factor_to_base', 1)->count() !== 1 || $matches->count() !== 1
            || $matches->first()->factor_to_base < 1
            || ($detail && strtolower((string) $detail->satuan_snapshot) !== strtolower($info['unit']))) {
            throw new RuntimeException('Satuan resep belum memiliki konversi yang pasti. Periksa master item.');
        }
        if ($detail) {
            $info['unit_price'] = $detail->harga_satuan;
            $info['account'] = $detail->kode_akun_pendapatan;
            $info['factor_to_base'] = $detail->stock_factor_snapshot ?? $matches->first()->factor_to_base;
        }

        if ($info['factor_to_base'] < 1 || $info['unit_price'] < 0 || trim((string) $info['account']) === '') {
            throw new RuntimeException('Snapshot satuan atau harga tagihan resep tidak valid.');
        }

        return $info;
    }

    public function canAdjust(DetailTransaksi $detail, TransaksiPenjualan $trx): bool
    {
        if (! $this->ordinary($detail, $trx)) {
            return false;
        }
        try {
            $this->assertDraft($trx);
            $this->snapshot($trx, $detail->eResepItem, $detail);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    private function assertDraft(TransaksiPenjualan $trx): void
    {
        app(PosCartService::class)->assertEditable($trx);
        // An older active attempt must not be hidden by a newer terminal one.
        foreach ($trx->pembayarans()->get() as $payment) {
            $status = Pembayaran::normalizeQrisStatus($payment->status_pembayaran);
            if (in_array($status, Pembayaran::QRIS_PAID, true)
                || ($payment->metode_pembayaran === 'qris' && ! in_array($status, Pembayaran::QRIS_TERMINAL, true))) {
                throw new RuntimeException('Transaksi memiliki pembayaran aktif atau berhasil dan tidak dapat diubah.');
            }
        }
    }

    public function setQuantity(TransaksiPenjualan $trx, int $sourceId, int $qty, Kasir $cashier, bool $initial = false): void
    {
        DB::transaction(function () use ($trx, $sourceId, $qty, $cashier, $initial) {
            $trx = app(ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi);
            $this->assertCashier($trx, $cashier);
            $this->assertDraft($trx);
            app(ClinicalSaleClaimService::class)->assertOwner($trx);
            $source = EResepItem::with('item', 'eresep')->whereKey($sourceId)->lockForUpdate()->first();
            if (! $source || $source->eresep?->status_eresep !== 'final'
                || ($trx->id_eresep ? $source->id_eresep !== $trx->id_eresep
                    : (! $trx->id_rme || $source->eresep->id_rme !== $trx->id_rme))
                || $source->item?->tipe_item !== 'obat') {
                throw new RuntimeException('Baris obat tidak sesuai dengan e-Resep transaksi.');
            }
            if ($qty < 1 || $qty > $source->qty) {
                throw new RuntimeException('Jumlah tagihan harus antara 1 dan jumlah yang diresepkan. Gunakan Hapus untuk tidak membeli.');
            }
            if ($this->excluded($trx, $sourceId)) {
                throw new RuntimeException('Obat ini telah dikecualikan dari tagihan.');
            }
            if ($trx->detailTransaksis()->where('source', 'eresep')->whereNull('eresep_item_id')
                ->whereNull('racikan_component_type')->where('id_item', $source->id_item)->exists()) {
                throw new RuntimeException('Provenance tagihan resep tidak dapat dipastikan.');
            }
            $details = $trx->detailTransaksis()->where('eresep_item_id', $sourceId)->lockForUpdate()->get();
            $detail = $details->first();
            if ($details->count() > 1 || ($detail && ! $this->ordinary($detail, $trx))) {
                throw new RuntimeException('Provenance tagihan resep tidak dapat dipastikan.');
            }
            // An unchanged default in the initial selection is not an override.
            // Keep the existing full-import fallback for legacy unit configurations.
            if ($initial && ! $detail && $qty === $source->qty
                && ! PosPrescriptionBillingQuantity::where('id_transaksi', $trx->id_transaksi)
                    ->where('eresep_item_id', $sourceId)->exists()) {
                return;
            }
            $info = $this->snapshot($trx, $source, $detail);
            if ($qty > intdiv(2147483647, max(1, $info['unit_price']))
                || $qty > intdiv(2147483647, $info['factor_to_base'])) {
                throw new RuntimeException('Jumlah tagihan melebihi batas yang didukung.');
            }
            app(PosCartService::class)->assertAggregateStock($trx, $source->item, $qty, $info['factor_to_base'], $detail?->id_detail);
            $override = PosPrescriptionBillingQuantity::firstOrNew(['id_transaksi' => $trx->id_transaksi, 'eresep_item_id' => $sourceId]);
            if (! $override->exists) {
                $override->created_by = $cashier->user_id;
            }
            $override->fill(['billed_qty' => $qty, 'satuan_snapshot' => $info['unit'], 'stock_factor_snapshot' => $info['factor_to_base'],
                'harga_satuan' => $info['unit_price'], 'kode_akun_pendapatan' => $info['account'], 'updated_by' => $cashier->user_id])->save();
            if ($detail) {
                $detail->fill(['qty' => $qty, 'subtotal' => $qty * $info['unit_price'], 'stock_factor_snapshot' => $info['factor_to_base'],
                    'harga_satuan' => $info['unit_price'], 'satuan_snapshot' => $info['unit'], 'kode_akun_pendapatan' => $info['account']])->save();
            }
        });
    }
}
