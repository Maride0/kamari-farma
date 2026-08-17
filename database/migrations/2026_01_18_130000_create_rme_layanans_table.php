<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rme_layanans', function (Blueprint $table) {
            $table->id();
            $table->string('id_rme', 50);
            $table->string('jenis_layanan', 30);
            $table->string('nama_layanan');
            $table->unsignedInteger('qty')->default(1);
            $table->unsignedBigInteger('tarif');
            $table->text('catatan')->nullable();
            $table->timestamps();

            $table->foreign('id_rme')->references('id_rme')->on('rmes')->cascadeOnDelete();
            $table->index(['id_rme', 'jenis_layanan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rme_layanans');
    }
};
