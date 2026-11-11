<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Disposable fixtures for focused editing tests, without running migrations or seeders. */
class EResepEditingSchema
{
    public static function create(): void
    {
        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Prescription editing fixtures require SQLite :memory:.');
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
            $table->foreignId('user_id')->constrained();
            $table->timestamps();
        });
        Schema::create('pasiens', function (Blueprint $table) {
            $table->string('id_pasien')->primary();
            $table->string('nama_pasien');
            $table->string('no_rm');
            $table->timestamps();
        });
        Schema::create('rmes', function (Blueprint $table) {
            $table->string('id_rme')->primary();
            $table->string('id_pasien');
            $table->string('id_dokter');
            $table->date('tgl_kunjungan');
            $table->string('status_rme');
            $table->timestamps();
        });
        Schema::create('items', function (Blueprint $table) {
            $table->string('id_item')->primary();
            $table->string('nama_item');
            $table->string('tipe_item')->default('obat');
            $table->string('satuan')->default('tablet');
            $table->boolean('is_active')->default(true);
            $table->decimal('strength_value', 12, 6)->nullable();
            $table->string('strength_unit')->nullable();
            $table->string('strength_denominator_unit')->nullable();
            $table->boolean('dose_calculation_enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('satuans', function (Blueprint $table) {
            $table->id();
            $table->string('kode');
        });
        Schema::create('item_units', function (Blueprint $table) {
            $table->id();
            $table->string('id_item');
            $table->unsignedBigInteger('satuan_id');
            $table->integer('factor_to_base');
            $table->boolean('is_default')->default(true);
            $table->timestamps();
        });
        Schema::create('e_reseps', function (Blueprint $table) {
            $table->string('id_eresep')->primary();
            $table->string('id_rme')->unique();
            $table->string('id_pasien');
            $table->date('tgl_eresep')->nullable();
            $table->text('catatan')->nullable();
            $table->string('status_eresep')->default('draft');
            $table->timestamps();
        });
        Schema::create('e_resep_items', function (Blueprint $table) {
            $table->id();
            $table->string('id_eresep');
            $table->string('id_item');
            $table->string('nama_item_snapshot')->nullable();
            $table->string('satuan_snapshot')->nullable();
            $table->integer('qty');
            $table->string('dosis')->nullable();
            $table->string('aturan_pakai')->nullable();
            $table->text('catatan_item')->nullable();
            $table->timestamps();
            $table->foreign('id_eresep')->references('id_eresep')->on('e_reseps');
            $table->foreign('id_item')->references('id_item')->on('items');
        });
        Schema::create('e_resep_racikans', function (Blueprint $table) {
            $table->string('id_racikan')->primary();
            $table->string('id_eresep');
            $table->string('nama_racikan');
            $table->decimal('qty_hasil', 12, 3);
            $table->string('satuan_hasil_snapshot');
            $table->string('aturan_pakai')->nullable();
            $table->text('catatan')->nullable();
            $table->integer('urutan')->default(1);
            $table->timestamps();
        });
        Schema::create('e_resep_racikan_ingredients', function (Blueprint $table) {
            $table->id();
            $table->string('id_racikan');
            $table->string('id_item');
            $table->string('nama_item_snapshot')->nullable();
            $table->string('satuan_snapshot')->nullable();
            $table->decimal('qty', 30, 12);
            $table->string('dosis')->nullable();
            $table->text('catatan_item')->nullable();
            $table->integer('urutan')->default(1);
            $table->decimal('dose_value', 12, 6)->nullable();
            $table->string('dose_unit')->nullable();
            $table->decimal('strength_value_snapshot', 12, 6)->nullable();
            $table->string('strength_unit_snapshot')->nullable();
            $table->string('strength_denominator_snapshot')->nullable();
            $table->timestamps();
        });
    }
}
