<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Focused in-memory schema; never invokes application migrations or seeders. */
class AdminRevenueSchema
{
    public static function create(bool $accounts = true): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Revenue fixtures require an isolated in-memory database.');
        }
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            foreach (['name', 'email', 'username', 'password', 'role', 'status', 'remember_token'] as $field) {
                $table->string($field)->nullable();
            }
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });
        Schema::create('dokters', function (Blueprint $table) {
            $table->string('id_dokter')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('spesialisasi')->nullable();
            $table->timestamps();
        });
        Schema::create('pasiens', function (Blueprint $table) {
            $table->string('id_pasien')->primary();
            foreach (['nama_pasien', 'no_rm', 'tgl_lahir', 'jenis_kelamin'] as $field) {
                $table->string($field)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('rmes', function (Blueprint $table) {
            $table->string('id_rme')->primary();
            $table->string('id_pasien');
            $table->string('id_dokter')->nullable();
            $table->date('tgl_kunjungan');
            $table->string('status_rme');
            $table->timestamps();
        });
        Schema::create('items', function (Blueprint $table) {
            $table->string('id_item')->primary();
            $table->string('nama_item')->nullable();
            $table->string('tipe_item')->nullable();
            $table->string('kode_akun_pendapatan')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('transaksi_penjualans', function (Blueprint $table) {
            $table->string('id_transaksi')->primary();
            $table->string('no_transaksi');
            $table->date('tgl_transaksi');
            $table->integer('subtotal')->default(0);
            $table->integer('diskon')->default(0);
            $table->integer('total')->default(0);
            $table->string('status_pembayaran')->default('unpaid');
            $table->string('id_dokter')->nullable();
            $table->timestamps();
        });
        Schema::create('pembayarans', function (Blueprint $table) {
            $table->string('id_pembayaran')->primary();
            $table->string('id_transaksi');
            $table->dateTime('tgl_pembayaran')->nullable();
            $table->string('metode_pembayaran');
            $table->string('status_pembayaran');
            $table->integer('gross_amount')->default(0);
            $table->integer('fee_mdr')->default(0);
            $table->integer('net_amount')->default(0);
            $table->timestamps();
        });
        Schema::create('coas', function (Blueprint $table) {
            $table->string('kode_akun')->primary();
            $table->string('nama_akun');
            $table->string('tipe')->nullable();
            $table->string('status')->default('aktif');
            $table->timestamps();
        });
        Schema::create('jurnal_entries', function (Blueprint $table) {
            $table->id();
            $table->date('tgl_jurnal');
            $table->string('ref_type')->nullable();
            $table->string('ref_id')->nullable();
            $table->string('keterangan')->nullable();
            $table->string('kode_akun');
            $table->string('posisi_dr_cr');
            $table->integer('nominal');
            $table->string('assignment')->nullable();
            $table->timestamps();
        });
        Schema::create('detail_transaksis', function (Blueprint $table) {
            $table->increments('id_detail');
            $table->string('id_transaksi');
            $table->string('id_item')->nullable();
            $table->string('nama_item_snapshot')->nullable();
            $table->string('satuan_snapshot')->nullable();
            $table->integer('qty');
            $table->integer('harga_satuan');
            $table->integer('subtotal');
            $table->string('kode_akun_pendapatan');
            $table->string('source')->nullable();
            $table->timestamps();
        });
        Schema::create('visit_registrations', function (Blueprint $table) {
            $table->string('id_registrasi')->primary();
            $table->string('id_pasien')->nullable();
            $table->string('source')->nullable();
            $table->date('service_date')->nullable();
            $table->dateTime('reserved_at')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('session_start_at')->nullable();
            $table->dateTime('session_end_at')->nullable();
            $table->string('queue_status')->nullable();
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->string('value');
            $table->timestamps();
        });
        if ($accounts) {
            $definitions = \App\Services\AdminRevenueAnalyticsService::ACCOUNTS + [
                '414' => 'Potongan Penjualan', '111' => 'Kas / Bank', '112' => 'Bank',
                '113' => 'Dana QRIS dalam Settlement', '212' => 'Utang Jasa Dokter', '521' => 'Beban MDR QRIS',
            ];
            foreach ($definitions as $code => $name) {
                DB::table('coas')->insert(['kode_akun' => (string) $code, 'nama_akun' => $name,
                    'tipe' => str_starts_with((string) $code, '4') ? 'pendapatan' : ($code === 212 ? 'kewajiban' : ($code === 521 ? 'beban' : 'aset'))]);
            }
        }
    }
}
