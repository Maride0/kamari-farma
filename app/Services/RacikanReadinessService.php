<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\Item;
use App\Services\Kasir\RacikanPosComponentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class RacikanReadinessService
{
    public function itemErrors(?Item $item, string $type, bool $stockRequired = false): array
    {
        if (! $item) {
            return ['Item belum tersedia.'];
        }
        $errors = [];
        if (! $item->is_active || $item->tipe_item !== $type || ($type === 'lainnya' && app(\App\Services\Kasir\PosCartService::class)->isServiceItem($item))) {
            $errors[] = 'Tipe/status Item tidak valid.';
        }
        if ($item->harga_default <= 0) {
            $errors[] = 'Harga harus dikonfigurasi positif.';
        }
        $account = $item->akunPendapatan;
        if (! $account || ! in_array($account->tipe, ['pendapatan', 'revenue'], true) || $account->status !== 'aktif') {
            $errors[] = 'Akun pendapatan aktif belum valid.';
        }
        $units = $item->itemUnits()->with('satuan')->get();
        if ($units->isEmpty() || $units->where('is_default', true)->count() !== 1
            || $units->where('factor_to_base', 1)->count() !== 1
            || $units->contains(fn ($u) => $u->factor_to_base < 1 || trim((string) $u->satuan?->kode) === '')
            || $units->map(fn ($u) => strtolower(trim((string) $u->satuan?->kode)))->unique()->count() !== $units->count()
            || ($type === 'jasa' && $units->firstWhere('is_default', true)?->factor_to_base !== 1)) {
            $errors[] = 'ItemUnit/default/faktor konversi belum valid.';
        }
        if ($stockRequired && $item->stok < 1) {
            $errors[] = 'Stok kemasan belum tersedia.';
        }

        return $errors;
    }

    public function assertFeeConfigured(Item $item): void
    {
        $errors = $this->itemErrors($item, 'jasa');
        if ($errors !== []) {
            throw new RuntimeException('Konfigurasi Jasa Racik belum siap: '.implode(' ', $errors));
        }
    }

    public function inspect(?string $packagingId = RacikanPosComponentService::PACKAGING_ITEM_ID): array
    {
        $checks = [];
        $add = function (string $name, bool $pass, string $message) use (&$checks) {
            $checks[] = ['check' => $name, 'status' => $pass ? 'PASS' : 'FAIL', 'message' => $message];
        };
        $driver = DB::connection()->getDriverName();
        $version = $driver === 'sqlite' ? DB::selectOne('select sqlite_version() as version')->version : DB::selectOne('select version() as version')->version;
        $add('Database', true, $driver.' '.$version.($driver === 'sqlite' ? ' (bukan validasi InnoDB)' : ''));
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $engines = DB::table('information_schema.tables')->where('table_schema', DB::connection()->getDatabaseName())
                ->whereIn('table_name', ['transaksi_penjualans', 'detail_transaksis', 'racikan_pos_groups', 'pembayarans', 'prescription_pickup_queues', 'items', 'pharmacy_queue_sequences', 'item_units', 'e_reseps', 'e_resep_racikans', 'e_resep_racikan_ingredients', 'jurnal_entries'])->pluck('engine');
            $add('InnoDB', $engines->count() === 12 && $engines->every(fn ($engine) => strtolower($engine) === 'innodb'), 'Semua tabel transaksi/stock harus menggunakan InnoDB.');
        }
        $columns = ['e_resep_racikan_ingredient_id', 'e_resep_racikan_id', 'racikan_component_type', 'racikan_fee_slot', 'stock_factor_snapshot', 'item_type_snapshot', 'billing_resolution'];
        $add('Provenance', Schema::hasTable('detail_transaksis') && Schema::hasColumns('detail_transaksis', $columns), 'Kolom provenance R1.');
        $slot = Schema::hasTable('detail_transaksis') ? collect(Schema::getColumns('detail_transaksis'))->firstWhere('name', 'racikan_fee_slot') : null;
        $expression = strtolower(preg_replace('/[\s`()]/', '', $slot['generation']['expression'] ?? ''));
        $add('Generated fee slot', $expression === "casewhenracikan_component_type='fee'then1elsenullend", 'Fee slot harus dihitung database, bukan input aplikasi.');
        $add('Group state', Schema::hasTable('racikan_pos_groups'), 'Persistensi kelompok R3.');
        $add('Resolution marker', Schema::hasColumn('transaksi_penjualans', 'racikan_pos_resolved_at'), 'Marker resolusi.');
        foreach ([
            'detail_transaksis' => ['detail_racikan_ingredient_unique' => ['id_transaksi', 'e_resep_racikan_ingredient_id'], 'detail_racikan_packaging_unique' => ['id_transaksi', 'e_resep_racikan_id', 'id_item'], 'detail_racikan_fee_unique' => ['id_transaksi', 'racikan_fee_slot'], 'detail_transaksi_rme_layanan_unique' => ['id_transaksi', 'rme_layanan_id']],
            'racikan_pos_groups' => ['racikan_pos_group_unique' => ['id_transaksi', 'e_resep_racikan_id']],
            'prescription_pickup_queues' => ['prescription_pickup_queues_id_transaksi_unique' => ['id_transaksi']],
            'pembayarans' => ['pembayarans_order_id_unique' => ['order_id']],
        ] as $table => $indexes) {
            $actual = Schema::hasTable($table) ? collect(Schema::getIndexes($table)) : collect();
            foreach ($indexes as $name => $fields) {
                $add($name, $actual->contains(fn ($i) => $i['name'] === $name && $i['unique'] && $i['columns'] === $fields), 'UNIQUE '.implode(', ', $fields));
            }
        }
        foreach (['detail_transaksis' => ['e_resep_racikan_ingredient_id', 'e_resep_racikan_id'], 'racikan_pos_groups' => ['e_resep_racikan_id']] as $table => $fields) {
            $actual = Schema::hasTable($table) ? collect(Schema::getForeignKeys($table)) : collect();
            foreach ($fields as $field) {
                $target = $field === 'e_resep_racikan_ingredient_id' ? 'e_resep_racikan_ingredients' : 'e_resep_racikans';
                $targetColumn = $field === 'e_resep_racikan_ingredient_id' ? 'id' : 'id_racikan';
                $add($table.'.'.$field, $actual->contains(fn ($fk) => $fk['columns'] === [$field] && $fk['foreign_table'] === $target && $fk['foreign_columns'] === [$targetColumn] && strtolower($fk['on_delete']) === 'restrict'), 'FK DELETE RESTRICT.');
            }
        }
        $itemsReady = Schema::hasTable('items') && Schema::hasTable('item_units') && Schema::hasTable('coas');
        foreach ($packagingId === null ? ['415'] : ['415', '416'] as $code) {
            $account = Schema::hasTable('coas') ? Coa::find($code) : null;
            $add('Account '.$code, $account && $account->status === 'aktif' && in_array($account->tipe, ['pendapatan', 'revenue'], true), 'Akun pendapatan master racikan.');
        }
        $feeErrors = $itemsReady ? $this->itemErrors(Item::find(RacikanPosComponentService::FEE_ITEM_ID), 'jasa') : ['Master schema belum tersedia.'];
        $add(RacikanPosComponentService::FEE_ITEM_ID, $feeErrors === [], implode(' ', $feeErrors) ?: 'Master jasa siap.');
        if ($packagingId !== null) {
            $packaging = $itemsReady ? Item::find($packagingId) : null;
            $errors = $itemsReady ? $this->itemErrors($packaging, 'lainnya', true) : ['Master schema belum tersedia.'];
            if ($packaging && $packaging->kode_akun_pendapatan !== '416') {
                $errors[] = 'Akun pendapatan kemasan harus 416.';
            }
            if ($packagingId !== RacikanPosComponentService::PACKAGING_ITEM_ID) {
                $errors[] = 'Kemasan racikan harus ITM005 — Kertas Perkamen.';
            }
            $default = $packaging?->itemUnits()->with('satuan')->where('is_default', true)->first();
            if (! $default || $default->satuan?->kode !== 'lembar' || (int) $default->factor_to_base !== 1) {
                $errors[] = 'Satuan jual Kertas Perkamen harus lembar dengan faktor 1.';
            }
            $add('Packaging '.$packagingId, $errors === [], implode(' ', $errors) ?: 'Master kemasan siap; stok kebutuhan transaksi tetap divalidasi saat penjualan.');
        }

        return $checks;
    }
}
