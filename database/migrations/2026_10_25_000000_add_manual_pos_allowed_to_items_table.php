<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->boolean('manual_pos_allowed')->default(false)->after('is_active');
        });

        foreach ([
            'JSA005' => 'LAB: CEK GULA DARAH',
            'JSA006' => 'LAB: CEK KOLESTEROL',
            'JSA007' => 'LAB: CEK ASAM URAT',
        ] as $itemId => $canonicalName) {
            DB::table('items')->where('id_item', $itemId)
                ->where('tipe_item', 'jasa')
                ->where('nama_item', $canonicalName)
                ->update(['manual_pos_allowed' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn('manual_pos_allowed');
        });
    }
};
