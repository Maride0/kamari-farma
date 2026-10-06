<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('detail_transaksis', function (Blueprint $table) {
            $table->unsignedBigInteger('e_resep_racikan_ingredient_id')->nullable();
            $table->string('e_resep_racikan_id', 30)->nullable();
            $table->string('racikan_component_type', 20)->nullable();
            $table->unsignedInteger('stock_factor_snapshot')->nullable();
            $table->string('item_type_snapshot', 10)->nullable();
            $table->string('billing_resolution', 10)->nullable();
            // Derived by the database: callers cannot omit the slot to duplicate a fee.
            $table->unsignedTinyInteger('racikan_fee_slot')->nullable()
                ->virtualAs("CASE WHEN racikan_component_type = 'fee' THEN 1 ELSE NULL END");

            $table->foreign('e_resep_racikan_ingredient_id')
                ->references('id')->on('e_resep_racikan_ingredients')->restrictOnDelete();
            $table->foreign('e_resep_racikan_id')
                ->references('id_racikan')->on('e_resep_racikans')->restrictOnDelete();
            $table->unique(['id_transaksi', 'e_resep_racikan_ingredient_id'], 'detail_racikan_ingredient_unique');
            $table->unique(['id_transaksi', 'e_resep_racikan_id', 'id_item'], 'detail_racikan_packaging_unique');
            $table->unique(['id_transaksi', 'racikan_fee_slot'], 'detail_racikan_fee_unique');
        });

        Schema::table('transaksi_penjualans', function (Blueprint $table) {
            $table->dateTime('racikan_pos_resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('detail_transaksis', function (Blueprint $table) {
            $table->dropUnique('detail_racikan_ingredient_unique');
            $table->dropUnique('detail_racikan_packaging_unique');
            $table->dropUnique('detail_racikan_fee_unique');
            $table->dropForeign(['e_resep_racikan_ingredient_id']);
            $table->dropForeign(['e_resep_racikan_id']);
            $table->dropColumn([
                'e_resep_racikan_ingredient_id', 'e_resep_racikan_id',
                'racikan_fee_slot', 'racikan_component_type', 'stock_factor_snapshot',
                'item_type_snapshot', 'billing_resolution',
            ]);
        });

        Schema::table('transaksi_penjualans', function (Blueprint $table) {
            $table->dropColumn('racikan_pos_resolved_at');
        });
    }
};
