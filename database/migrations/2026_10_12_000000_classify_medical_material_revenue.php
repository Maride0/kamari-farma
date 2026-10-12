<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $account = DB::table('coas')->where('kode_akun', '417')->first();
            if ($account && ($account->nama_akun !== 'Penjualan Bahan/Alat Medis' || $account->tipe !== 'pendapatan')) {
                throw new RuntimeException('Kode akun 417 sudah digunakan untuk akun lain.');
            }
            if (! $account) {
                DB::table('coas')->insert([
                    'kode_akun' => '417', 'nama_akun' => 'Penjualan Bahan/Alat Medis',
                    'tipe' => 'pendapatan', 'status' => 'aktif', 'header_akun' => 'Pendapatan',
                    'header_id' => DB::table('coa_headers')->where('name', 'Pendapatan')->value('id'),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            // Exact approved material names only; preserve custom accounts and packaging.
            DB::table('items')->where('tipe_item', 'lainnya')
                ->where('id_item', '!=', 'ITM005')->where('kode_akun_pendapatan', '411')
                ->whereIn(DB::raw('LOWER(TRIM(nama_item))'), [
                    'masker nebulizer', 'masker nebulizer dewasa', 'sarung tangan medis',
                    'spuit', 'kasa', 'kasa steril',
                ])->update(['kode_akun_pendapatan' => '417']);
        });
    }

    public function down(): void
    {
        // Data correction is intentionally retained: reverting could corrupt custom
        // assignments or remove an account referenced by new transaction snapshots.
    }
};
