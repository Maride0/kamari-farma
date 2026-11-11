<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('coa_opening_balances')) {
            return;
        }

        // Never discard historical amounts. Review/export any records before retrying.
        if (DB::table('coa_opening_balances')->exists()) {
            throw new RuntimeException('Cannot remove coa_opening_balances: the table contains records. Preserve and review the opening-balance data before retrying.');
        }

        Schema::drop('coa_opening_balances');
    }

    public function down(): void
    {
        if (Schema::hasTable('coa_opening_balances')) {
            return;
        }

        // Restore the original empty schema; up() only permits removal of an empty table.
        Schema::create('coa_opening_balances', function (Blueprint $table) {
            $table->id();
            $table->string('kode_akun', 20);
            $table->date('as_of_date');
            $table->bigInteger('amount');
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['kode_akun', 'as_of_date']);
            $table->index(['kode_akun', 'as_of_date']);
            $table->index('as_of_date');
        });
    }
};
