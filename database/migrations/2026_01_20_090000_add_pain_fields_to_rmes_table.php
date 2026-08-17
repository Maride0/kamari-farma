<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->string('lokasi_nyeri', 255)->nullable()->after('tinggi_badan');
            $table->unsignedTinyInteger('skala_nyeri')->nullable()->after('lokasi_nyeri');
            $table->decimal('lingkar_kepala', 6, 2)->nullable()->after('skala_nyeri');
            $table->decimal('lingkar_perut', 6, 2)->nullable()->after('lingkar_kepala');
        });
    }

    public function down(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->dropColumn([
                'lokasi_nyeri',
                'skala_nyeri',
                'lingkar_kepala',
                'lingkar_perut',
            ]);
        });
    }
};
