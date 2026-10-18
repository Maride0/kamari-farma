<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_fee_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('doctor_id', 20);
            $table->string('doctor_name_snapshot');
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->unsignedBigInteger('total_amount');
            $table->enum('payment_source', ['cash', 'bank']);
            $table->string('payment_account_code', 20);
            $table->string('payment_account_name_snapshot');
            $table->dateTime('paid_at');
            $table->text('note')->nullable();
            $table->string('settlement_reference', 30)->unique();
            $table->string('payer_name_snapshot')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('facility_name_snapshot');
            $table->text('facility_address_snapshot')->nullable();
            $table->string('facility_phone_snapshot')->nullable();
            $table->string('facility_sia_snapshot')->nullable();
            $table->timestamps();
            $table->foreign('doctor_id')->references('id_dokter')->on('dokters')->restrictOnDelete();
            $table->foreign('payment_account_code')->references('kode_akun')->on('coas')->restrictOnDelete();
            $table->index(['doctor_id', 'period_year', 'period_month'], 'doctor_fee_settlement_period_index');
        });

        Schema::create('doctor_fee_settlement_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_id')->constrained('doctor_fee_settlements')->restrictOnDelete();
            $table->unsignedBigInteger('entitlement_journal_entry_id')->unique('doctor_fee_entitlement_unique');
            $table->string('payment_id', 30);
            $table->string('transaction_id', 30);
            $table->string('transaction_number_snapshot', 30);
            $table->unsignedBigInteger('entitlement_amount');
            $table->unsignedBigInteger('consultation_gross_snapshot');
            $table->string('patient_id', 20)->nullable();
            $table->string('patient_name_snapshot')->nullable();
            $table->string('patient_no_rm_snapshot', 30)->nullable();
            $table->string('rme_id_snapshot', 30)->nullable();
            $table->date('recognition_date');
            $table->timestamps();
            $table->foreign('entitlement_journal_entry_id', 'doctor_fee_detail_entitlement_fk')->references('id')->on('jurnal_entries')->restrictOnDelete();
            $table->foreign('payment_id')->references('id_pembayaran')->on('pembayarans')->restrictOnDelete();
            $table->foreign('transaction_id')->references('id_transaksi')->on('transaksi_penjualans')->restrictOnDelete();
            $table->foreign('patient_id')->references('id_pasien')->on('pasiens')->restrictOnDelete();
        });

        Schema::table('jurnal_entries', function (Blueprint $table) {
            $table->foreignId('doctor_fee_settlement_id')->nullable()
                ->constrained('doctor_fee_settlements')->restrictOnDelete();
            $table->unique(['doctor_fee_settlement_id', 'posisi_dr_cr'], 'doctor_fee_journal_side_unique');
        });
    }

    public function down(): void
    {
        Schema::table('jurnal_entries', function (Blueprint $table) {
            $table->dropForeign(['doctor_fee_settlement_id']);
            $table->dropUnique('doctor_fee_journal_side_unique');
            $table->dropColumn('doctor_fee_settlement_id');
        });
        Schema::dropIfExists('doctor_fee_settlement_details');
        Schema::dropIfExists('doctor_fee_settlements');
    }
};
