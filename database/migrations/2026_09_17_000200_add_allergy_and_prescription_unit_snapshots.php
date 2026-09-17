<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pasiens', function (Blueprint $table) {
            $table->text('alergi')->nullable()->after('no_telp');
        });

        Schema::table('e_resep_items', function (Blueprint $table) {
            $table->string('satuan_snapshot', 20)->nullable()->after('nama_item_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('e_resep_items', function (Blueprint $table) {
            $table->dropColumn('satuan_snapshot');
        });

        Schema::table('pasiens', function (Blueprint $table) {
            $table->dropColumn('alergi');
        });
    }
};
