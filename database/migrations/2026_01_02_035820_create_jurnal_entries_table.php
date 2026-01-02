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
    Schema::create('jurnal_entries', function (Blueprint $table) {
        $table->bigIncrements('id');

        $table->date('tgl_jurnal');

        /**
         * referensi sumber jurnal:
         * transaksi  : pengakuan pendapatan
         * pembayaran : pembayaran customer (cash / QRIS)
         * settlement : dana masuk ke bank + MDR
         */
        $table->string('ref_type', 30)->nullable();
        $table->string('ref_id', 30)->nullable();

        $table->string('keterangan')->nullable();

        // akun & nilai
        $table->string('kode_akun', 20);
        $table->enum('posisi_dr_cr', ['D', 'K']);
        $table->integer('nominal');

        /**
         * assignment / note-to-payee
         * contoh: no_transaksi / order_id
         */
        $table->string('assignment')->nullable();

        $table->timestamps();

        $table->foreign('kode_akun')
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
        Schema::dropIfExists('jurnal_entries');
    }
};
