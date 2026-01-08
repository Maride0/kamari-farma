<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
   public function up(): void
    {
        Schema::table('pasiens', function (Blueprint $table) {
            if (! Schema::hasColumn('pasiens', 'nama_pasien')) {
                $table->string('nama_pasien')->after('id_pasien'); // adjust after() sesuai kolom kamu
            }
        });
    }

    public function down(): void
    {
        Schema::table('pasiens', function (Blueprint $table) {
            if (Schema::hasColumn('pasiens', 'nama_pasien')) {
                $table->dropColumn('nama_pasien');
            }
        });
    }

};
