<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_practice_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('id_dokter', 20);
            $table->unsignedTinyInteger('weekday'); // ISO: Monday = 1, Sunday = 7.
            $table->time('start_time');
            $table->time('end_time');
            $table->timestamps();
            $table->foreign('id_dokter')->references('id_dokter')->on('dokters')->restrictOnDelete();
            $table->unique(['id_dokter', 'weekday', 'start_time', 'end_time'], 'doctor_schedule_interval_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_practice_schedules');
    }
};
