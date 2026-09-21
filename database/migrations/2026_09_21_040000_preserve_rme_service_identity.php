<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rme_layanans', function (Blueprint $table) {
            $table->string('id_item', 30)->nullable()->after('id_rme');
            $table->string('kode_akun_pendapatan_snapshot', 20)->nullable()->after('tarif');
            $table->foreign('id_item')->references('id_item')->on('items')->nullOnDelete();
            $table->index(['id_rme', 'id_item']);
        });

        Schema::table('detail_transaksis', function (Blueprint $table) {
            $table->unsignedBigInteger('rme_layanan_id')->nullable()->after('eresep_item_id');
            $table->foreign('rme_layanan_id')->references('id')->on('rme_layanans')->nullOnDelete();
            $table->unique(['id_transaksi', 'rme_layanan_id'], 'detail_transaksi_rme_layanan_unique');
        });
    }

    public function down(): void
    {
        Schema::table('detail_transaksis', function (Blueprint $table) {
            $table->dropForeign(['rme_layanan_id']);
            $table->dropUnique('detail_transaksi_rme_layanan_unique');
            $table->dropColumn('rme_layanan_id');
        });

        Schema::table('rme_layanans', function (Blueprint $table) {
            $table->dropForeign(['id_item']);
            $table->dropIndex(['id_rme', 'id_item']);
            $table->dropColumn(['id_item', 'kode_akun_pendapatan_snapshot']);
        });
    }
};
