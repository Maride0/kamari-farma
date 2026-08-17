<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE rmes MODIFY status_rme ENUM('draft', 'claimed', 'final') NOT NULL DEFAULT 'draft'");

            return;
        }

        Schema::table('rmes', function (Blueprint $table) {
            $table->enum('status_rme', ['draft', 'claimed', 'final'])
                ->default('draft')
                ->change();
        });
    }

    public function down(): void
    {
        DB::table('rmes')->where('status_rme', 'claimed')->update([
            'status_rme' => 'draft',
        ]);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE rmes MODIFY status_rme ENUM('draft', 'final') NOT NULL DEFAULT 'draft'");

            return;
        }

        Schema::table('rmes', function (Blueprint $table) {
            $table->enum('status_rme', ['draft', 'final'])
                ->default('draft')
                ->change();
        });
    }
};
