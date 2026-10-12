<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // 413 is occupied by Pendapatan Jasa Laboratorium; never rename it.
            $account = DB::table('coas')->where('kode_akun', '418')->lockForUpdate()->first();
            if ($account && ($account->nama_akun !== 'Pendapatan Tindakan Medis'
                || $account->tipe !== 'pendapatan' || $account->status !== 'aktif')) {
                throw new RuntimeException('Kode akun 418 sudah digunakan untuk akun lain atau tidak aktif.');
            }
            if (! $account) {
                DB::table('coas')->insert([
                    'kode_akun' => '418', 'nama_akun' => 'Pendapatan Tindakan Medis',
                    'tipe' => 'pendapatan', 'status' => 'aktif', 'header_akun' => 'Pendapatan',
                    'header_id' => DB::table('coa_headers')->where('name', 'Pendapatan')->value('id'),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            foreach (['JSA002' => 'TINDAKAN: NEBULIZER', 'JSA003' => 'TINDAKAN: RAWAT LUKA',
                'JSA004' => 'TINDAKAN: SUNTIK IM'] as $id => $name) {
                $item = DB::table('items')->where('id_item', $id)->lockForUpdate()->first();
                // Exact identity, type, name and legacy account; preserve custom mappings.
                if ($item && $item->tipe_item === 'jasa' && $item->nama_item === $name
                    && $item->kode_akun_pendapatan === '412') {
                    DB::table('items')->where('id_item', $id)->where('kode_akun_pendapatan', '412')
                        ->update(['kode_akun_pendapatan' => '418']);
                }
            }
        });
    }

    public function down(): void
    {
        // Retain the correction and account: new immutable detail/journal
        // snapshots may reference it, and custom mappings cannot be restored safely.
    }
};
