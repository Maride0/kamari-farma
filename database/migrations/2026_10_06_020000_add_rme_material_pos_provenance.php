<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('detail_transaksis', function (Blueprint $table) {
            $table->unsignedBigInteger('rme_layanan_material_id')->nullable();
            $table->foreign('rme_layanan_material_id')
                ->references('id')->on('rme_layanan_materials')->restrictOnDelete();
            $table->unique(['id_transaksi', 'rme_layanan_material_id'], 'detail_rme_material_unique');
        });
    }

    public function down(): void
    {
        Schema::table('detail_transaksis', function (Blueprint $table) {
            $table->dropUnique('detail_rme_material_unique');
            $table->dropForeign(['rme_layanan_material_id']);
            $table->dropColumn('rme_layanan_material_id');
        });
    }
};
