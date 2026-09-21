<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visit_registrations', function (Blueprint $table) {
            $table->dateTime('queue_positioned_at')->nullable()->after('queue_status');
            $table->index(['doctor_practice_schedule_id', 'service_date', 'queue_status', 'queue_positioned_at'], 'visit_registration_operational_queue_index');
        });
    }

    public function down(): void
    {
        Schema::table('visit_registrations', function (Blueprint $table) {
            $table->dropIndex('visit_registration_operational_queue_index');
            $table->dropColumn('queue_positioned_at');
        });
    }
};
