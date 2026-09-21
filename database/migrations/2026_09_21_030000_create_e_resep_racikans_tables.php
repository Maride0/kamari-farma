<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('e_resep_racikans', function (Blueprint $table) {
            $table->string('id_racikan', 30)->primary();
            $table->string('id_eresep', 30);
            $table->string('nama_racikan', 150);
            $table->decimal('qty_hasil', 12, 3);
            $table->string('satuan_hasil_snapshot', 30);
            $table->string('aturan_pakai', 150)->nullable();
            $table->text('catatan')->nullable();
            $table->unsignedInteger('urutan')->default(1);
            $table->timestamps();

            $table->foreign('id_eresep')
                ->references('id_eresep')
                ->on('e_reseps')
                ->cascadeOnDelete();
            $table->index(['id_eresep', 'urutan']);
        });

        Schema::create('e_resep_racikan_ingredients', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_racikan', 30);
            $table->string('id_item', 30);
            $table->string('nama_item_snapshot')->nullable();
            $table->string('satuan_snapshot', 20)->nullable();
            $table->decimal('qty', 12, 3);
            $table->string('dosis', 50)->nullable();
            $table->text('catatan_item')->nullable();
            $table->unsignedInteger('urutan')->default(1);
            $table->timestamps();

            $table->foreign('id_racikan')
                ->references('id_racikan')
                ->on('e_resep_racikans')
                ->cascadeOnDelete();
            $table->foreign('id_item')
                ->references('id_item')
                ->on('items')
                ->restrictOnDelete();
            $table->index(['id_racikan', 'urutan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('e_resep_racikan_ingredients');
        Schema::dropIfExists('e_resep_racikans');
    }
};
