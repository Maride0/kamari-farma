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
    Schema::create('transaksi_penjualans', function (Blueprint $table) {
        $table->string('id_transaksi', 30)->primary();
        $table->string('no_transaksi', 30)->unique();

        // relasi aktor
        $table->string('id_pasien', 20)->nullable();
        $table->string('id_dokter', 20)->nullable();
        $table->string('id_kasir', 20)->nullable();

        // sumber transaksi (misal dari RME / e-Resep)
        $table->string('id_rme', 30)->nullable();
        $table->string('id_eresep', 30)->nullable();

        $table->date('tgl_transaksi');

        // nilai transaksi
        $table->integer('subtotal')->default(0);
        $table->integer('diskon')->default(0);
        $table->integer('total')->default(0);

        // status pembayaran
        $table->enum('status_pembayaran', [
            'unpaid',
            'pending',
            'paid',
            'failed',
            'cancelled'
        ])->default('unpaid');

        // support customer display / second screen
        $table->string('display_token', 64)->nullable()->unique();

        $table->timestamps();

        // foreign keys
        $table->foreign('id_pasien')
            ->references('id_pasien')
            ->on('pasiens')
            ->nullOnDelete();

        $table->foreign('id_dokter')
            ->references('id_dokter')
            ->on('dokters')
            ->nullOnDelete();

        $table->foreign('id_kasir')
            ->references('id_kasir')
            ->on('kasirs')
            ->nullOnDelete();

        $table->foreign('id_rme')
            ->references('id_rme')
            ->on('rmes')
            ->nullOnDelete();

        $table->foreign('id_eresep')
            ->references('id_eresep')
            ->on('e_reseps')
            ->nullOnDelete();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transaksi_penjualans');
    }
};
