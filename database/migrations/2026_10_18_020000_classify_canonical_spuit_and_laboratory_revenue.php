<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $targets = [
                'ITM002' => ['Spuit 3 mL', 'lainnya', '411', '417', 'Penjualan Bahan/Alat Medis'],
                'JSA005' => ['LAB: CEK GULA DARAH', 'jasa', '412', '413', 'Pendapatan Jasa Laboratorium'],
                'JSA006' => ['LAB: CEK KOLESTEROL', 'jasa', '412', '413', 'Pendapatan Jasa Laboratorium'],
                'JSA007' => ['LAB: CEK ASAM URAT', 'jasa', '412', '413', 'Pendapatan Jasa Laboratorium'],
            ];
            foreach ($targets as $id => [$name, $type, $from, $to, $accountName]) {
                $item = DB::table('items')->where('id_item', $id)->lockForUpdate()->first();
                // Preserve reused identities and explicit custom account assignments.
                if (! $item || $item->nama_item !== $name || $item->tipe_item !== $type
                    || $item->kode_akun_pendapatan !== $from) {
                    continue;
                }
                $account = DB::table('coas')->where('kode_akun', $to)->lockForUpdate()->first();
                if (! $account || $account->nama_akun !== $accountName
                    || $account->tipe !== 'pendapatan' || $account->status !== 'aktif') {
                    throw new RuntimeException('Akun pendapatan tujuan '.$to.' belum tersedia atau tidak sesuai.');
                }
                DB::table('items')->where('id_item', $id)->where('kode_akun_pendapatan', $from)
                    ->update(['kode_akun_pendapatan' => $to]);
            }
        });
    }

    public function down(): void
    {
        // Forward-only master correction: later custom assignments and historical
        // transaction/journal snapshots must never be guessed or reversed.
    }
};
