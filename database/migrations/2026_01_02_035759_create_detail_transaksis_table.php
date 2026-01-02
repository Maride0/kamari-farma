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
    Schema::create('detail_transaksis', function (Blueprint $table) {
        $table->bigIncrements('id_detail');

        $table->string('id_transaksi', 30);

        // item master
        $table->string('id_item', 30)->nullable();

        // kalau berasal dari e-Resep
        $table->unsignedBigInteger('eresep_item_id')->nullable();

        // snapshot (biar aman historis)
        $table->string('nama_item_snapshot')->nullable();
        $table->string('satuan_snapshot', 20)->nullable();

        // kuantitas & harga
        $table->integer('qty');
        $table->integer('harga_satuan')->default(0);
        $table->integer('subtotal')->default(0);

        // akun pendapatan (opsi A – wajib)
        $table->string('kode_akun_pendapatan', 20);

        // sumber item
        $table->enum('source', ['eresep', 'manual'])->default('manual');

        $table->timestamps();

        // foreign keys
        $table->foreign('id_transaksi')
            ->references('id_transaksi')
            ->on('transaksi_penjualans')
            ->cascadeOnDelete();

        $table->foreign('id_item')
            ->references('id_item')
            ->on('items')
            ->nullOnDelete();

        $table->foreign('eresep_item_id')
            ->references('id')
            ->on('e_resep_items')
            ->nullOnDelete();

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
        Schema::dropIfExists('detail_transaksis');
    }
};
