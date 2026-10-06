<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->move('JSA_RACIK', 'JSA010', true);
    }

    public function down(): void
    {
        // Restore identity/references without overwriting subsequently configured prices.
        $this->move('JSA010', 'JSA_RACIK', false);
    }

    private function move(string $from, string $to, bool $normalize): void
    {
        DB::transaction(function () use ($from, $to, $normalize) {
            $item = DB::table('items')->where('id_item', $from)->lockForUpdate()->first();
            if (! $item) {
                return; // Fresh databases receive JSA010 through the normal master seeder.
            }
            if (DB::table('items')->where('id_item', $to)->exists()) {
                throw new RuntimeException('Kode tujuan Jasa Racik sudah digunakan: '.$to.'. Migrasi dibatalkan tanpa menggabungkan Item.');
            }
            if ($item->tipe_item !== 'jasa' || strtoupper(trim($item->nama_item)) !== 'JASA RACIK'
                || $item->kode_akun_pendapatan !== '415') {
                throw new RuntimeException('Master asal bukan Jasa Racik yang valid. Migrasi dibatalkan.');
            }
            $units = DB::table('item_units')->where('id_item', $from)->lockForUpdate()->get();
            if ($normalize && ($units->count() !== 1 || (int) $units->first()->factor_to_base !== 1 || ! $units->first()->is_default)) {
                throw new RuntimeException('Satuan Jasa Racik tidak tunggal atau tidak valid. Periksa konfigurasi sebelum migrasi.');
            }
            $payload = (array) $item;
            $payload['id_item'] = $to;
            if ($normalize) {
                $payload = array_replace($payload, ['nama_item' => 'JASA RACIK', 'satuan' => null,
                    'harga_default' => 10000, 'stok' => 0, 'is_active' => true, 'updated_at' => now()]);
            }
            DB::table('items')->insert($payload);

            // Keep FK enforcement enabled: create the parent, move every actual FK,
            // then delete the old parent. Transaction snapshots are never rewritten.
            foreach (Schema::getTables() as $table) {
                foreach (Schema::getForeignKeys($table['name']) as $foreign) {
                    if ($foreign['foreign_table'] === 'items' && $foreign['foreign_columns'] === ['id_item']) {
                        DB::table($table['name'])->where($foreign['columns'][0], $from)
                            ->update([$foreign['columns'][0] => $to]);
                    }
                }
            }
            if ($normalize) {
                $unit = DB::table('satuans')->where('kode', 'unit')->first();
                $unitId = $unit?->id ?? DB::table('satuans')->insertGetId([
                    'kode' => 'unit', 'nama' => 'Unit', 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('item_units')->where('id_item', $to)->update(['satuan_id' => $unitId]);
            }
            DB::table('items')->where('id_item', $from)->delete();
        });
    }
};
