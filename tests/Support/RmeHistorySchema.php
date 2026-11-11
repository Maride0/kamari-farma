<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Disposable history fixtures; no migrations, seeders or application database access. */
class RmeHistorySchema
{
    public static function create(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        EResepEditingSchema::create();
        Schema::table('dokters', fn (Blueprint $table) => $table->string('spesialisasi')->nullable());
        Schema::table('pasiens', function (Blueprint $table) {
            foreach (['tgl_lahir', 'jenis_kelamin', 'alergi'] as $field) {
                $table->string($field)->nullable();
            }
        });
        Schema::table('rmes', function (Blueprint $table) {
            $table->dateTime('registered_at')->nullable();
            $table->unsignedBigInteger('icd10_code_id')->nullable();
            foreach (['keluhan', 'pemeriksaan', 'assessment', 'tindakan', 'diagnosis', 'diagnosis_text', 'tekanan_darah', 'nadi', 'suhu', 'rr', 'spo2', 'berat_badan', 'tinggi_badan', 'lingkar_kepala', 'lingkar_perut', 'lokasi_nyeri', 'skala_nyeri'] as $field) {
                $table->string($field)->nullable();
            }
        });
        Schema::table('e_reseps', function (Blueprint $table) {
            $table->string('id_rme')->nullable()->change();
            $table->string('id_pasien')->nullable()->change();
            $table->string('source')->default('internal');
        });
        Schema::create('icd10_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('rme_layanans', function (Blueprint $table) {
            $table->id();
            $table->string('id_rme');
        });
        Schema::create('visit_registrations', function (Blueprint $table) {
            $table->id();
            $table->string('id_rme');
        });
    }
}
