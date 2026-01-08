<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('e_reseps', function (Blueprint $table) {
            $table->dropForeign(['id_rme']);
            $table->dropUnique(['id_rme']);
        });

        Schema::table('e_reseps', function (Blueprint $table) {
            $table->string('id_rme', 30)->nullable()->change();
            $table->unique('id_rme');

            $table->string('id_pasien', 30)->nullable()->after('id_rme');
            $table->string('source', 20)->default('internal')->after('id_rme');
            $table->string('external_doctor_name')->nullable()->after('source');
            $table->string('external_doctor_sip')->nullable()->after('external_doctor_name');
            $table->string('external_clinic_name')->nullable()->after('external_doctor_sip');
            $table->string('diagnosis_text')->nullable()->after('catatan');
            $table->text('notes')->nullable()->after('diagnosis_text');
        });

        Schema::table('e_reseps', function (Blueprint $table) {
            $table->foreign('id_rme')
                ->references('id_rme')
                ->on('rmes')
                ->nullOnDelete();
            $table->foreign('id_pasien')
                ->references('id_pasien')
                ->on('pasiens')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('e_reseps', function (Blueprint $table) {
            $table->dropForeign(['id_rme']);
            $table->dropForeign(['id_pasien']);
            $table->dropUnique(['id_rme']);
            $table->dropColumn([
                'id_pasien',
                'source',
                'external_doctor_name',
                'external_doctor_sip',
                'external_clinic_name',
                'diagnosis_text',
                'notes',
            ]);
        });

        Schema::table('e_reseps', function (Blueprint $table) {
            $table->string('id_rme', 30)->nullable(false)->change();
            $table->unique('id_rme');

            $table->foreign('id_rme')
                ->references('id_rme')
                ->on('rmes')
                ->cascadeOnDelete();
        });
    }
};
