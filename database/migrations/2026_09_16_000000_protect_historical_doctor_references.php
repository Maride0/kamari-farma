<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['rmes', 'transaksi_penjualans'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['id_dokter']);
                $table->foreign('id_dokter')->references('id_dokter')->on('dokters')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['rmes', 'transaksi_penjualans'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['id_dokter']);
                $table->foreign('id_dokter')->references('id_dokter')->on('dokters')->nullOnDelete();
            });
        }
    }
};
