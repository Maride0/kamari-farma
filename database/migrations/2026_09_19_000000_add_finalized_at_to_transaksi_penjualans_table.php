<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transaksi_penjualans', 'finalized_at')) {
            Schema::table('transaksi_penjualans', function (Blueprint $table) {
                $table->dateTime('finalized_at')->nullable()->after('status_pembayaran');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('transaksi_penjualans', 'finalized_at')) {
            Schema::table('transaksi_penjualans', function (Blueprint $table) {
                $table->dropColumn('finalized_at');
            });
        }
    }
};
