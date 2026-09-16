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

            app(TransactionIdentityService::class)->assertFinalizable($trx);

            if (JurnalEntry::where('ref_type', 'revenue')
                ->where('ref_id', $trx->id_transaksi)
                ->exists()) {
                return $trx->refresh();
            }

            $trx->load(['detailTransaksis.item']);

            if ($trx->detailTransaksis->isEmpty()) {
                throw new RuntimeException('Transaksi harus memiliki minimal 1 detail.');
            }

            $qtyByItem = [];
            foreach ($trx->detailTransaksis as $detail) {
                $item = $detail->item;
                if (! $item || $item->tipe_item === 'jasa') {
                    continue;
                }
                $cartService = app(PosCartService::class);
                $unitInfo = $cartService->resolveUnitInfo($item, $detail->satuan_snapshot ?? $item->satuan);
                $baseQty = $cartService->toBaseQty((int) $detail->qty, $unitInfo['factor_to_base']);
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

            $totalNet = 0;
            $totalPpn = 0;

            foreach ($trx->detailTransaksis as $detail) {
                $net = data_get($detail, 'subtotal_net');
                if ($net === null) {
                    $net = $detail->subtotal;
                }

                $ppn = data_get($detail, 'ppn_amount', 0);

                $totalNet += (int) $net;
                $totalPpn += (int) $ppn;
            }

            $totalTagihan = $totalNet + $totalPpn;
            $updates = [];
            $table = 'transaksi_penjualans';

            if (Schema::hasColumn($table, 'subtotal')) {
                $updates['subtotal'] = $totalNet;
            }
            if (Schema::hasColumn($table, 'total_ppn')) {
                $updates['total_ppn'] = $totalPpn;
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
            $trx->save();

            app(GenerateJurnalService::class)->postRevenue($trx);

            return $trx->refresh();
        });
    }
}
