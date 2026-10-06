<?php

namespace App\Services;

use App\Models\TransaksiPenjualan;
use App\Models\Item;
use App\Models\JurnalEntry;
use App\Services\Kasir\PosCartService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class TransaksiPostingService
{
    public function finalize(TransaksiPenjualan $trx): TransaksiPenjualan
    {
        return DB::transaction(function () use ($trx) {
            $trx = TransaksiPenjualan::whereKey($trx->id_transaksi)
                ->lockForUpdate()
                ->firstOrFail();

            if ($trx->finalized_at !== null) {
                return $trx->refresh();
            }

            app(TransactionIdentityService::class)->assertFinalizable($trx);

            // Preserve the existing read-only behavior for transactions that
            // were already posted before Phase A. This does not create a
            // journal; it only marks the old lifecycle as finalized without
            // repeating any irreversible work.
            if (JurnalEntry::where('ref_type', 'revenue')
                ->where('ref_id', $trx->id_transaksi)
                ->exists()) {
                $trx->finalized_at = now();
                $trx->save();

                return $trx->refresh();
            }

            $trx->load(['detailTransaksis.item']);

            if ($trx->detailTransaksis->isEmpty()) {
                throw new RuntimeException('Transaksi harus memiliki minimal 1 detail.');
            }

            if ($trx->racikan_pos_resolved_at === null
                && $trx->detailTransaksis->contains(fn ($detail) => $detail->e_resep_racikan_ingredient_id !== null)) {
                throw new RuntimeException('Selesaikan resolusi seluruh bahan racikan sebelum finalisasi.');
            }

            $qtyByItem = [];
            foreach ($trx->detailTransaksis as $detail) {
                $item = $detail->item;
                $isRacikanIngredient = $detail->racikan_component_type === 'ingredient'
                    && $detail->e_resep_racikan_ingredient_id !== null;
                if (! $item || (! $isRacikanIngredient && $item->tipe_item === 'jasa')) {
                    continue;
                }
                $cartService = app(PosCartService::class);
                $baseQty = $cartService->stockBaseQty($detail, $item);
                $qtyByItem[$detail->id_item] = ($qtyByItem[$detail->id_item] ?? 0) + $baseQty;
            }

            if ($qtyByItem !== []) {
                $items = Item::whereIn('id_item', array_keys($qtyByItem))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id_item');

                foreach ($qtyByItem as $idItem => $qty) {
                    $item = $items->get($idItem);
                    if (! $item) {
                        throw new RuntimeException('Item tidak ditemukan untuk pengurangan stok.');
                    }

                    $available = (int) ($item->stok ?? 0);
                    if ($available < $qty) {
                        throw new RuntimeException("Stok tidak cukup untuk {$item->nama_item}.");
                    }

                    $item->stok = $available - $qty;
                    $item->save();
                }
            }

            $totals = app(TransactionTotalService::class)->calculate($trx);
            $totalTagihan = $totals['total'];
            $updates = [];
            $table = 'transaksi_penjualans';

            if (Schema::hasColumn($table, 'subtotal')) {
                $updates['subtotal'] = $totals['subtotal'];
            }
            if (Schema::hasColumn($table, 'total_ppn')) {
                $updates['total_ppn'] = 0;
            }
            if (Schema::hasColumn($table, 'total')) {
                $updates['total'] = $totalTagihan;
            }
            if (Schema::hasColumn($table, 'grand_total')) {
                $updates['grand_total'] = $totalTagihan;
            }
            if (Schema::hasColumn($table, 'total_bayar')) {
                $updates['total_bayar'] = $totalTagihan;
            }
            if (Schema::hasColumn($table, 'total_tagihan')) {
                $updates['total_tagihan'] = $totalTagihan;
            }

            $updates['status_pembayaran'] = 'unpaid';

            $trx->fill($updates);
            $trx->finalized_at = now();
            $trx->save();

            return $trx->refresh();
        });
    }
}
