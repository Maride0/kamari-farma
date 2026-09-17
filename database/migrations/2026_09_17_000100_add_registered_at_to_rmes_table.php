<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->dateTime('registered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rmes', function (Blueprint $table) {
            $table->dropColumn('registered_at');
        });
    }
};
