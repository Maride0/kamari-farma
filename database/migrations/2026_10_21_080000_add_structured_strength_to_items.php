<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->decimal('strength_value', 12, 6)->nullable();
            $table->string('strength_unit', 10)->nullable();
            $table->string('strength_denominator_unit', 20)->nullable();
            $table->boolean('dose_calculation_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn(['strength_value', 'strength_unit', 'strength_denominator_unit', 'dose_calculation_enabled']);
        });
    }
};
