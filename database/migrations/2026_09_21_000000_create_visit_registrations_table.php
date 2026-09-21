<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visit_registrations', function (Blueprint $table) {
            $table->string('id_registrasi', 40)->primary();
            $table->string('id_pasien', 20);
            $table->string('id_dokter', 20);
            $table->foreignId('doctor_practice_schedule_id')->nullable()
                ->constrained('doctor_practice_schedules')->nullOnDelete();
            $table->string('id_rme', 30)->nullable()->unique();
            $table->date('service_date');
            $table->dateTime('session_start_at');
            $table->dateTime('session_end_at');
            $table->unsignedInteger('queue_number');
            $table->string('source', 20);
            $table->string('attendance_status', 20);
            $table->string('queue_status', 20);
            $table->dateTime('reserved_at')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('called_at')->nullable();
            $table->dateTime('skipped_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('no_show_at')->nullable();
            $table->timestamps();

            $table->foreign('id_pasien')->references('id_pasien')->on('pasiens')->restrictOnDelete();
            $table->foreign('id_dokter')->references('id_dokter')->on('dokters')->restrictOnDelete();
            $table->foreign('id_rme')->references('id_rme')->on('rmes')->nullOnDelete();

            $table->unique(
                ['doctor_practice_schedule_id', 'service_date', 'queue_number'],
                'visit_registration_queue_scope_unique'
            );
            $table->index(['id_pasien', 'id_dokter', 'service_date'], 'visit_registration_identity_index');
            $table->index(['id_dokter', 'service_date', 'queue_status'], 'visit_registration_queue_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visit_registrations');
    }
};
