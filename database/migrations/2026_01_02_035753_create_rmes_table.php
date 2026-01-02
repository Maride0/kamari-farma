<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('rmes', function (Blueprint $table) {
            $table->string('id_rme', 30)->primary();

            $table->string('id_pasien', 20);
            $table->string('id_dokter', 20)->nullable();

            $table->date('tgl_kunjungan');

            // SOAP minimal tapi lengkap
            $table->text('keluhan')->nullable();      // S
            $table->text('pemeriksaan')->nullable();  // O (free text biar fleksibel)
            $table->text('assessment')->nullable();   // A
            $table->text('diagnosis')->nullable();
            $table->text('tindakan')->nullable();     // P

            $table->enum('status_rme', ['draft', 'final'])->default('draft');
            $table->timestamps();

            $table->foreign('id_pasien')->references('id_pasien')->on('pasiens')->cascadeOnDelete();
            $table->foreign('id_dokter')->references('id_dokter')->on('dokters')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rmes');
    }
};
