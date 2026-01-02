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
    Schema::create('pembayarans', function (Blueprint $table) {
        $table->string('id_pembayaran', 30)->primary();

        $table->string('id_transaksi', 30);

        $table->dateTime('tgl_pembayaran')->nullable();
        $table->enum('metode_pembayaran', ['cash', 'qris'])->default('cash');

        /**
         * status pembayaran:
         * unpaid            : belum dibayar
         * paid_by_customer  : customer sudah bayar (QR scan / cash diterima)
         * settled_to_bank   : dana masuk ke rekening bank
         * failed            : gagal
         * expired           : QR expired
         */
        $table->enum('status_pembayaran', [
            'unpaid',
            'paid_by_customer',
            'settled_to_bank',
            'failed',
            'expired'
        ])->default('unpaid');

        // nilai pembayaran
        $table->integer('gross_amount')->default(0); // total transaksi
        $table->integer('fee_mdr')->default(0);      // beban MDR
        $table->integer('net_amount')->default(0);   // diterima bank

        // Midtrans / payment gateway refs
        $table->string('order_id')->nullable()->unique();
        $table->string('gateway_transaction_id')->nullable();
        $table->string('snap_token')->nullable(); // QRIS / Snap token

        $table->timestamps();

        $table->foreign('id_transaksi')
            ->references('id_transaksi')
            ->on('transaksi_penjualans')
            ->cascadeOnDelete();
    });
}


    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pembayarans');
    }
};
