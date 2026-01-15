<?php

namespace App\Services;

use App\Models\TransaksiPenjualan;
use Illuminate\Support\Facades\DB;

class InvoiceNumberService
{
    public function ensureInvoiceNumber(TransaksiPenjualan $trx): ?string
    {
        $column = TransaksiPenjualan::invoiceColumn();
        if (! $column) {
            return null;
        }

        $locked = TransaksiPenjualan::whereKey($trx->id_transaksi)->lockForUpdate()->first();
        if (! $locked) {
            return null;
        }

        $current = $locked->{$column};
        if (! empty($current)) {
            return $current;
        }

        $next = $this->generateNextInvoiceNumber($column);
        if (! $next) {
            return null;
        }

        $locked->{$column} = $next;
        $locked->save();

        $trx->{$column} = $next;

        return $next;
    }

    private function generateNextInvoiceNumber(string $column): ?string
    {
        return $this->nextSimple($column);
    }

    private function nextSimple(string $column): string
    {
        $max = DB::table('transaksi_penjualans')
            ->whereRaw("{$column} REGEXP '^INV-[0-9]{6}$'")
            ->selectRaw("MAX(CAST(SUBSTRING({$column}, 5) AS UNSIGNED)) as max_no")
            ->lockForUpdate()
            ->value('max_no');

        $next = ((int) $max) + 1;

        return 'INV-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }
}
