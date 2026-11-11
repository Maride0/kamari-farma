<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Isolated fixtures only; no application migrations or seeders. */
class JournalReportSchema
{
    public static function create(bool $accounts = true): void
    {
        AdminRevenueSchema::create($accounts);
        Schema::table('coas', function (Blueprint $table) {
            $table->unsignedBigInteger('header_id')->nullable();
            $table->string('header_akun')->nullable();
            $table->string('normal_balance_override')->nullable();
        });
        Schema::create('coa_headers', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->string('normal_balance')->nullable();
        });
        Schema::table('transaksi_penjualans', function (Blueprint $table) {
            foreach (['id_pasien', 'id_rme', 'id_eresep'] as $field) {
                $table->string($field)->nullable();
            }
            $table->timestamp('finalized_at')->nullable();
        });
        Schema::table('pembayarans', function (Blueprint $table) {
            $table->integer('mdr_amount')->nullable();
            $table->string('order_id')->nullable();
            $table->string('gateway_transaction_id')->nullable();
        });
        Schema::table('jurnal_entries', fn (Blueprint $table) => $table->unsignedBigInteger('doctor_fee_settlement_id')->nullable());
        Schema::create('doctor_fee_settlements', function (Blueprint $table) {
            $table->id();
            foreach (['doctor_id', 'doctor_name_snapshot', 'payment_source', 'payment_account_code', 'payment_account_name_snapshot', 'settlement_reference'] as $field) {
                $table->string($field)->nullable();
            }
            $table->integer('period_year');
            $table->integer('period_month');
        });
    }
}
