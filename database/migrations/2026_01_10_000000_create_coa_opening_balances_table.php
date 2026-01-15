<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coa_opening_balances', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('kode_akun', 20);
            $table->date('as_of_date');
            $table->integer('amount');
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['kode_akun', 'as_of_date']);
            $table->index('as_of_date');
            $table->index(['kode_akun', 'as_of_date']);

            $table->foreign('kode_akun')
                ->references('kode_akun')
                ->on('coas')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coa_opening_balances');
    }
};
