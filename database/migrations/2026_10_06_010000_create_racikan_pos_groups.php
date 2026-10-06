<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('racikan_pos_groups', function (Blueprint $table) {
            $table->id();
            $table->string('id_transaksi', 30);
            $table->string('e_resep_racikan_id', 30);
            $table->boolean('is_removed')->default(false);
            // NULL means the cashier has not decided whether packaging is needed.
            $table->boolean('packaging_required')->nullable();
            $table->dateTime('packaging_resolved_at')->nullable();
            $table->dateTime('ingredients_resolved_at')->nullable();
            $table->timestamps();
            $table->foreign('id_transaksi')->references('id_transaksi')->on('transaksi_penjualans')->cascadeOnDelete();
            $table->foreign('e_resep_racikan_id')->references('id_racikan')->on('e_resep_racikans')->restrictOnDelete();
            $table->unique(['id_transaksi', 'e_resep_racikan_id'], 'racikan_pos_group_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('racikan_pos_groups');
    }
};
