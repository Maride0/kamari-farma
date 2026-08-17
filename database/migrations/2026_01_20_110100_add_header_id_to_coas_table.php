<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coas', function (Blueprint $table) {
            $table->foreignId('header_id')
                ->nullable()
                ->after('header_akun')
                ->constrained('coa_headers');
        });
    }

    public function down(): void
    {
        Schema::table('coas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('header_id');
        });
    }
};
