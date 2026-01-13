<?php

namespace App\Services\Kasir;

use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PosCartService
{
    public function isLocked(TransaksiPenjualan $trx): bool
    {
        if ($trx->status_pembayaran !== 'unpaid') {
            return true;
        }

        return Pembayaran::where('id_transaksi', $trx->id_transaksi)
            ->where('metode_pembayaran', 'qris')
            ->where('status_pembayaran', 'unpaid')
            ->exists();
    }

    public function assertEditable(TransaksiPenjualan $trx): void
    {
        if ($this->isLocked($trx)) {
            throw new RuntimeException('Pembayaran sudah dibuat. Batalkan/reset pembayaran dulu untuk mengubah keranjang.');
        }
    }

    public function attachEresep(TransaksiPenjualan $trx, string $idEresep, array $selectedItemIds): int
    {
        return DB::transaction(function () use ($trx, $idEresep, $selectedItemIds) {
            $trx = TransaksiPenjualan::whereKey($trx->id_transaksi)
                ->lockForUpdate()
                ->firstOrFail();

            $eresep = EResep::where('id_eresep', $idEresep)
                ->lockForUpdate()
                ->first();

            if (! $eresep || $eresep->status_eresep !== 'final') {
                throw new RuntimeException('e-Resep belum final atau tidak ditemukan.');
            }

            if ($trx->id_eresep && $trx->id_eresep !== $eresep->id_eresep) {
                throw new RuntimeException('Transaksi sudah terhubung dengan e-Resep lain.');
            }

            if ($selectedItemIds === []) {
                throw new RuntimeException('Pilih minimal 1 item e-Resep.');
            }

            if (! $trx->id_eresep) {
                $trx->id_eresep = $eresep->id_eresep;
                $trx->save();
            }

            $eresepItems = EResepItem::with('item')
                ->where('id_eresep', $eresep->id_eresep)
                ->whereIn('id', $selectedItemIds)
                ->get();

            if ($eresepItems->isEmpty()) {
                throw new RuntimeException('Item e-Resep tidak ditemukan.');
            }

            $added = 0;

            foreach ($eresepItems as $eItem) {
                $item = $eItem->item;
                if (! $item) {
                    throw new RuntimeException("Item resep {$eItem->id_item} tidak ditemukan.");
                }

                $exists = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                    ->where('eresep_item_id', $eItem->id)
                    ->exists();

                if ($exists) {
                    continue;
                }

                $qty = max((int) ($eItem->qty ?? 1), 1);
                $harga = (int) $item->harga_default;
                $namaSnapshot = $eItem->nama_item_snapshot ?: $item->nama_item;

                DetailTransaksi::create([
                    'id_transaksi' => $trx->id_transaksi,
                    'id_item' => $item->id_item,
                    'eresep_item_id' => $eItem->id,
                    'nama_item_snapshot' => $namaSnapshot,
                    'satuan_snapshot' => $item->satuan,
                    'qty' => $qty,
                    'harga_satuan' => $harga,
                    'subtotal' => $qty * $harga,
                    'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                    'source' => 'eresep',
                ]);

                $added++;
            }

            return $added;
        });
    }
}
