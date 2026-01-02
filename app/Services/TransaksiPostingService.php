<?php

namespace App\Services;

use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class TransaksiPostingService
{
    public function finalize(TransaksiPenjualan $trx): TransaksiPenjualan
    {
        return DB::transaction(function () use ($trx) {
            $trx->load('detailTransaksis');

            if ($trx->detailTransaksis->isEmpty()) {
                throw new RuntimeException('Transaksi harus memiliki minimal 1 detail.');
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
