<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('e_resep_racikan_ingredients', function (Blueprint $table) {
            $table->decimal('dose_value', 12, 6)->nullable();
            $table->string('dose_unit', 10)->nullable();
            $table->decimal('strength_value_snapshot', 12, 6)->nullable();
            $table->string('strength_unit_snapshot', 10)->nullable();
            $table->string('strength_denominator_snapshot', 20)->nullable();
            $table->decimal('qty', 24, 12)->change();
        });
    }

    public function down(): void
    {
        Schema::table('e_resep_racikan_ingredients', function (Blueprint $table) {
            $table->dropColumn(['dose_value', 'dose_unit', 'strength_value_snapshot', 'strength_unit_snapshot', 'strength_denominator_snapshot']);
            $table->decimal('qty', 12, 3)->change();
        });
    }
};
