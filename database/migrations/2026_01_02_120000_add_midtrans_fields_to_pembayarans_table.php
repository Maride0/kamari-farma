<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pembayarans', function (Blueprint $table) {
            $table->dateTime('settled_at')->nullable()->after('tgl_pembayaran');
            $table->unsignedBigInteger('mdr_amount')->nullable()->after('fee_mdr');
            $table->string('midtrans_transaction_id')->nullable()->index()->after('gateway_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('pembayarans', function (Blueprint $table) {
            $table->dropColumn([
                'settled_at',
                'mdr_amount',
                'midtrans_transaction_id',
            ]);
        });
    }
};