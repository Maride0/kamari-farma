<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->unsignedBigInteger('icd10_code_id')->nullable()->after('diagnosis');
            $table->string('diagnosis_text')->nullable()->after('icd10_code_id');

            $table->foreign('icd10_code_id')
                ->references('id')
                ->on('icd10_codes')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->dropForeign(['icd10_code_id']);
            $table->dropColumn(['icd10_code_id', 'diagnosis_text']);
        });
    }
};
