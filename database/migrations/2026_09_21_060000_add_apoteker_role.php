<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'kasir', 'dokter', 'apoteker'])
                ->default('kasir')
                ->change();
        });
    }

    public function down(): void
    {
        if (DB::table('users')->where('role', 'apoteker')->exists()) {
            throw new \RuntimeException('Cannot remove apoteker role while pharmacist users still exist.');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'kasir', 'dokter'])
                ->default('kasir')
                ->change();
        });
    }
};
