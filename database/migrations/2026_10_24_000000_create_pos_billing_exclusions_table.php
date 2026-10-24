<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_billing_exclusions', function (Blueprint $table) {
            $table->id();
            $table->string('id_transaksi', 30);
            $table->string('source_type', 30);
            $table->string('source_id', 40);
            $table->timestamps();

            $table->foreign('id_transaksi')->references('id_transaksi')
                ->on('transaksi_penjualans')->cascadeOnDelete();
            $table->unique(['id_transaksi', 'source_type', 'source_id'], 'pos_billing_exclusion_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_billing_exclusions');
    }
};
