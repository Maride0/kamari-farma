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
        Schema::create('kasirs', function (Blueprint $table) {
            $table->string('id_kasir', 20)->primary();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->integer('shift_jaga')->nullable();

            // untuk display transaksi aktif (second screen)
            $table->string('active_transaksi_id', 30)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kasirs');
    }
};
