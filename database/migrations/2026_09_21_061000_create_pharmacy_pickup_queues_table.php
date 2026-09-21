<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pharmacy_queue_sequences', function (Blueprint $table) {
            $table->date('queue_date')->primary();
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();
        });

        Schema::create('prescription_pickup_queues', function (Blueprint $table) {
            $table->string('id_queue', 30)->primary();
            $table->string('id_transaksi', 30)->unique();
            $table->string('id_eresep', 30)->nullable();
            $table->date('queue_date');
            $table->unsignedInteger('queue_number');
            $table->dateTime('queued_at');
            $table->enum('status', ['waiting', 'preparing', 'ready', 'completed', 'cancelled'])
                ->default('waiting');
            $table->dateTime('preparing_at')->nullable();
            $table->dateTime('ready_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            $table->foreign('id_transaksi')
                ->references('id_transaksi')
                ->on('transaksi_penjualans')
                ->restrictOnDelete();
            $table->foreign('id_eresep')
                ->references('id_eresep')
                ->on('e_reseps')
                ->nullOnDelete();
            $table->unique(['queue_date', 'queue_number'], 'pharmacy_queue_date_number_unique');
            $table->index(['queue_date', 'status'], 'pharmacy_queue_date_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_pickup_queues');
        Schema::dropIfExists('pharmacy_queue_sequences');
    }
};
