<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coa_opening_balances', function (Blueprint $table) {
            $table->id();
            $table->string('kode_akun', 20);
            $table->date('as_of_date');
            $table->bigInteger('amount');
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['kode_akun', 'as_of_date']);
            $table->index(['kode_akun', 'as_of_date']);
            $table->index('as_of_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coa_opening_balances');
    }
};
