<?php

namespace App\Services\Kasir;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Illuminate\Support\Str;

class PosCartService
{
    public function isLocked(TransaksiPenjualan $trx): bool
    {
        if ($trx->status_pembayaran !== 'unpaid') {
            return true;
        }

        $inProgressStatuses = ['pending', 'created', 'authorize', 'unpaid'];

        $latestQris = Pembayaran::where('id_transaksi', $trx->id_transaksi)
            ->where('metode_pembayaran', 'qris')
            ->latest('created_at')
            ->first();

        return $latestQris
            && in_array($latestQris->status_pembayaran, $inProgressStatuses, true);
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

    public function ensureEresepDraft(TransaksiPenjualan $trx): EResep
    {
        return DB::transaction(function () use ($trx) {
            $trx = TransaksiPenjualan::whereKey($trx->id_transaksi)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $trx->id_pasien) {
                throw new RuntimeException('Pilih pasien terlebih dahulu.');
            }

            if ($trx->id_eresep) {
                $eresep = EResep::whereKey($trx->id_eresep)->lockForUpdate()->first();
                if ($eresep) {
                    if (! $eresep->id_pasien && $trx->id_pasien) {
                        $eresep->id_pasien = $trx->id_pasien;
                        $eresep->save();
                    }
                    return $eresep->refresh();
                }
            }

            if ($trx->id_rme) {
                $existing = EResep::where('id_rme', $trx->id_rme)->lockForUpdate()->first();
                if ($existing) {
                    if (! $existing->id_pasien && $trx->id_pasien) {
                        $existing->id_pasien = $trx->id_pasien;
                        $existing->save();
                    }
                    $trx->id_eresep = $existing->id_eresep;
                    $trx->save();
                    return $existing->refresh();
                }
            }

            $eresep = new EResep();
            $eresep->id_eresep = $this->generateId('ERSP');
            $eresep->id_rme = $trx->id_rme;
            $eresep->id_pasien = $trx->id_pasien;
            $eresep->tgl_eresep = now()->toDateString();
            $eresep->status_eresep = 'draft';
            $eresep->source = $trx->id_rme ? 'internal' : 'external';
            if (! $trx->id_rme && $trx->id_dokter) {
                $dokter = Dokter::with('user')->whereKey($trx->id_dokter)->first();
                $eresep->external_doctor_name = $dokter?->user?->name ?? $trx->id_dokter;
            }
            $eresep->save();

            $trx->id_eresep = $eresep->id_eresep;
            $trx->save();

            return $eresep->refresh();
        });
    }

    public function addEresepItem(TransaksiPenjualan $trx, string $idItem, int $qty = 1): DetailTransaksi
    {
        return DB::transaction(function () use ($trx, $idItem, $qty) {
            $trx = TransaksiPenjualan::whereKey($trx->id_transaksi)
                ->lockForUpdate()
                ->firstOrFail();

            $eresep = $this->ensureEresepDraft($trx);
            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final, tidak bisa diubah.');
            }
            $item = Item::whereKey($idItem)->firstOrFail();

            $qty = max($qty, 1);
            $detail = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                ->where('id_item', $item->id_item)
                ->where('source', 'eresep')
                ->first();

            if ($detail && $detail->eresep_item_id) {
                $eItem = EResepItem::whereKey($detail->eresep_item_id)->first();
                if ($eItem) {
                    $eItem->qty = (int) $eItem->qty + $qty;
                    $eItem->save();
                }
                $detail->qty += $qty;
                $detail->subtotal = $detail->qty * (int) $detail->harga_satuan;
                $detail->save();

                return $detail;
            }

            $eItem = EResepItem::create([
                'id_eresep' => $eresep->id_eresep,
                'id_item' => $item->id_item,
                'nama_item_snapshot' => $item->nama_item,
                'qty' => $qty,
                'catatan_item' => 'kasir_pos',
            ]);

            $detail = DetailTransaksi::create([
                'id_transaksi' => $trx->id_transaksi,
                'id_item' => $item->id_item,
                'eresep_item_id' => $eItem->id,
                'nama_item_snapshot' => $item->nama_item,
                'satuan_snapshot' => $item->satuan,
                'qty' => $qty,
                'harga_satuan' => (int) $item->harga_default,
                'subtotal' => $qty * (int) $item->harga_default,
                'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                'source' => 'eresep',
            ]);

            return $detail;
        });
    }

    public function removeEresepDetail(TransaksiPenjualan $trx, int $detailId): void
    {
        DB::transaction(function () use ($trx, $detailId) {
            $detail = DetailTransaksi::whereKey($detailId)
                ->where('id_transaksi', $trx->id_transaksi)
                ->where('source', 'eresep')
                ->first();

            if (! $detail) {
                return;
            }
            $detail->delete();
        });
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }
}
