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
        Schema::create('e_reseps', function (Blueprint $table) {
            $table->string('id_eresep', 30)->primary();

            // 1 RME -> 0..1 e-Resep (paling realistis)
            $table->string('id_rme', 30)->unique();

            $table->date('tgl_eresep')->nullable();
            $table->text('catatan')->nullable();
            $table->enum('status_eresep', ['draft', 'final'])->default('draft');

            $table->timestamps();

            $table->foreign('id_rme')
                ->references('id_rme')
                ->on('rmes')
                ->cascadeOnDelete();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('e_reseps');
    }
};

