<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rme_layanan_materials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rme_layanan_id');
            $table->string('id_item', 30)->nullable();
            $table->string('nama_item_snapshot');
            $table->decimal('qty', 12, 3);
            $table->string('satuan_snapshot', 30);
            $table->text('catatan')->nullable();
            $table->unsignedInteger('urutan')->default(1);
            $table->timestamps();

            $table->foreign('rme_layanan_id')
                ->references('id')
                ->on('rme_layanans')
                ->cascadeOnDelete();
            $table->foreign('id_item')
                ->references('id_item')
                ->on('items')
                ->nullOnDelete();
            $table->index(['rme_layanan_id', 'urutan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rme_layanan_materials');
    }
};
