<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_units', function (Blueprint $table) {
            $table->id();
            $table->string('id_item');
            $table->unsignedBigInteger('satuan_id');
            $table->unsignedInteger('factor_to_base')->default(1);
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['id_item', 'satuan_id']);
            $table->foreign('id_item')->references('id_item')->on('items')->cascadeOnDelete();
            $table->foreign('satuan_id')->references('id')->on('satuans')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_units');
    }
};
