<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add only the Phase C rows that are absent from an existing database.
     *
     * This is deliberately not a seeder: deployment runs migrations without
     * necessarily rerunning seeders, and existing account/settings values must
     * remain authoritative.
     */
    public function up(): void
    {
        $now = now();

        $accounts = [
            '112' => [
                'nama_akun' => 'Bank',
                'tipe' => 'aset',
                'header_akun' => 'Aset Lancar',
            ],
            '113' => [
                'nama_akun' => 'Dana QRIS dalam Settlement',
                'tipe' => 'aset',
                'header_akun' => 'Aset Lancar',
            ],
            '521' => [
                'nama_akun' => 'Beban MDR QRIS',
                'tipe' => 'beban',
                'header_akun' => 'Beban',
            ],
        ];

        foreach ($accounts as $code => $account) {
            if (DB::table('coas')->where('kode_akun', $code)->exists()) {
                continue;
            }

            $attributes = [
                'kode_akun' => $code,
                'nama_akun' => $account['nama_akun'],
                'tipe' => $account['tipe'],
                'header_akun' => $account['header_akun'],
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (Schema::hasColumn('coas', 'status')) {
                $attributes['status'] = 'aktif';
            }

            if (Schema::hasColumn('coas', 'header_id')) {
                $attributes['header_id'] = null;
            }

            if (Schema::hasColumn('coas', 'normal_balance_override')) {
                $attributes['normal_balance_override'] = null;
            }

            DB::table('coas')->insert($attributes);
        }

        $settings = [
            'coa_kas_code' => '111',
            'coa_bank_code' => '112',
            'coa_qris_settlement_code' => '113',
            'coa_mdr_qris_code' => '521',
            'qris_mdr_percent' => '0.007',
        ];

        foreach ($settings as $key => $value) {
            if (DB::table('settings')->where('key', $key)->exists()) {
                continue;
            }

            DB::table('settings')->insert([
                'key' => $key,
                'value' => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Cache::forget("settings.$key");
        }
    }

    /**
     * Conditional inserts do not retain row provenance in the database.
     *
     * Leaving this migration's down operation empty is safer than deleting a
     * row that an administrator may have customized or already used.
     */
    public function down(): void
    {
        // Intentionally conservative: never remove potentially customized data.
    }
};
