<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescription_pickup_queues', function (Blueprint $table) {
            $table->foreignId('preparing_by')->nullable()->after('preparing_at')->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->after('completed_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('prescription_pickup_queues', function (Blueprint $table) {
            $table->dropForeign(['preparing_by']);
            $table->dropForeign(['completed_by']);
            $table->dropColumn(['preparing_by', 'completed_by']);
        });
    }
};
