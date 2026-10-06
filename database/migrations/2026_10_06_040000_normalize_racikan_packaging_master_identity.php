<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $legacy = DB::table('items')->where('id_item', 'ITM_PERKAMEN')->lockForUpdate()->first();
            $canonical = DB::table('items')->where('id_item', 'ITM005')->lockForUpdate()->first();
            if ($legacy && $canonical) {
                throw new RuntimeException('ITM_PERKAMEN dan ITM005 sama-sama tersedia. Migrasi dibatalkan; Item tidak digabungkan.');
            }
            $item = $legacy ?? $canonical;
            if (! $item) {
                return; // Fresh databases use the normal master seeder.
            }
            if ($item->tipe_item !== 'lainnya' || strtolower(trim($item->nama_item)) !== 'kertas perkamen') {
                throw new RuntimeException('Kode kemasan digunakan untuk Item lain. Migrasi dibatalkan.');
            }
            $account = DB::table('coas')->where('kode_akun', '416')->first();
            if (! $account || $account->status !== 'aktif' || ! in_array($account->tipe, ['pendapatan', 'revenue'], true)) {
                throw new RuntimeException('Akun pendapatan kemasan 416 belum valid. Migrasi dibatalkan.');
            }
            if ($legacy) {
                $payload = (array) $legacy;
                $payload['id_item'] = 'ITM005';
                $payload['kode_akun_pendapatan'] = '416';
                DB::table('items')->insert($payload);
                // Parent first, then all actual Item FKs, then old parent deletion.
                // FK checks stay enabled; transaction snapshots never change.
                foreach (Schema::getTables() as $table) {
                    foreach (Schema::getForeignKeys($table['name']) as $foreign) {
                        if ($foreign['foreign_table'] === 'items' && $foreign['foreign_columns'] === ['id_item']) {
                            DB::table($table['name'])->where($foreign['columns'][0], 'ITM_PERKAMEN')
                                ->update([$foreign['columns'][0] => 'ITM005']);
                        }
                    }
                }
                DB::table('items')->where('id_item', 'ITM_PERKAMEN')->delete();
            } elseif ($canonical->kode_akun_pendapatan !== '416') {
                DB::table('items')->where('id_item', 'ITM005')->update(['kode_akun_pendapatan' => '416']);
            }
            $setting = DB::table('settings')->where('key', 'racikan_packaging_mappings')->lockForUpdate()->first();
            if ($setting) {
                $mappings = json_decode($setting->value, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($mappings)) {
                    throw new RuntimeException('Konfigurasi pemetaan kemasan tidak valid. Migrasi dibatalkan.');
                }
                $changed = false;
                foreach ($mappings as &$mapping) {
                    if (is_array($mapping) && ($mapping['id_item'] ?? null) === 'ITM_PERKAMEN') {
                        $mapping['id_item'] = 'ITM005';
                        $changed = true;
                    }
                }
                unset($mapping);
                if ($changed) {
                    DB::table('settings')->where('id', $setting->id)->update(['value' => json_encode($mappings, JSON_THROW_ON_ERROR)]);
                }
            }
        });
        Cache::forget('settings.racikan_packaging_mappings');
    }

    public function down(): void
    {
        // Forward-only data normalization. Reversing would rename an administrator's
        // pre-existing ITM005 and cannot safely restore its original account.
        // No schema is added; preserve configured masters, purchases, and mappings.
    }
};
