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
        Schema::create('items', function (Blueprint $table) {
            $table->string('id_item', 30)->primary();

            $table->string('nama_item');
            $table->enum('tipe_item', ['obat', 'jasa', 'lainnya'])->default('obat');

            $table->string('satuan', 20)->nullable();
            $table->integer('harga_default')->default(0);

            // opsi A: mapping akun pendapatan per item (lebih rapi)
            $table->string('kode_akun_pendapatan', 20);

            // kalau mau nonaktifin item tanpa hapus
            $table->boolean('is_active')->default(true);

            // optional (kalau kamu mau siapin stok tapi belum dipakai)
            // $table->integer('stok')->nullable();

            $table->timestamps();

            $table->foreign('kode_akun_pendapatan')
                ->references('kode_akun')
                ->on('coas')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('items');
    }
};
