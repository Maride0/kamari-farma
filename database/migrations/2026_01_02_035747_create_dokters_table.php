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
        Schema::create('dokters', function (Blueprint $table) {
            $table->string('id_dokter', 20)->primary();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('nomor_str', 50)->nullable();
            $table->string('nomor_izin_praktik', 50)->nullable();
            $table->enum('spesialisasi', ['umum', 'gigi', 'anak', 'penyakit_dalam', 'lainnya'])->default('umum');
            $table->string('jadwal_praktek')->nullable();
            $table->timestamps();
        }); 
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dokters');
    }
};
