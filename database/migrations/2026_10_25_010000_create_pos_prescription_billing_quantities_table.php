<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_prescription_billing_quantities', function (Blueprint $table) {
            $table->id();
            $table->string('id_transaksi', 30);
            $table->unsignedBigInteger('eresep_item_id');
            $table->unsignedInteger('billed_qty');
            $table->string('satuan_snapshot', 20);
            $table->unsignedInteger('stock_factor_snapshot');
            $table->unsignedInteger('harga_satuan');
            $table->string('kode_akun_pendapatan', 20);
            // Immutable actor IDs for the draft audit, independent of account deletion.
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by');
            $table->timestamps();
            $table->unique(['id_transaksi', 'eresep_item_id'], 'pos_prescription_billing_quantity_unique');
            $table->foreign('id_transaksi')->references('id_transaksi')->on('transaksi_penjualans')->cascadeOnDelete();
            $table->foreign('eresep_item_id')->references('id')->on('e_resep_items')->restrictOnDelete();
            $table->foreign('kode_akun_pendapatan')->references('kode_akun')->on('coas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_prescription_billing_quantities');
    }
};
