<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
   public function up(): void
{
    Schema::create('e_resep_items', function (Blueprint $table) {
        $table->bigIncrements('id');

        $table->string('id_eresep', 30);
        $table->string('id_item', 30);

        // snapshot optional (biar resep lama aman kalau nama item berubah)
        $table->string('nama_item_snapshot')->nullable();

        $table->integer('qty');
        $table->string('dosis', 50)->nullable();
        $table->string('aturan_pakai', 150)->nullable();
        $table->text('catatan_item')->nullable();

        $table->timestamps();

        $table->foreign('id_eresep')
            ->references('id_eresep')
            ->on('e_reseps')
            ->cascadeOnDelete();

        $table->foreign('id_item')
            ->references('id_item')
            ->on('items')
            ->restrictOnDelete();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('e_resep_items');
    }
};
