<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->string('tekanan_darah', 20)->nullable()->after('pemeriksaan');
            $table->unsignedInteger('nadi')->nullable()->after('tekanan_darah');
            $table->decimal('suhu', 4, 1)->nullable()->after('nadi');
            $table->unsignedInteger('rr')->nullable()->after('suhu');
            $table->unsignedInteger('spo2')->nullable()->after('rr');
            $table->decimal('berat_badan', 5, 1)->nullable()->after('spo2');
            $table->decimal('tinggi_badan', 5, 1)->nullable()->after('berat_badan');
        });
    }

    public function down(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->dropColumn([
                'tekanan_darah',
                'nadi',
                'suhu',
                'rr',
                'spo2',
                'berat_badan',
                'tinggi_badan',
            ]);
        });
    }
};
