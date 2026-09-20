<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('coas')
            ->where('kode_akun', '412')
            ->where('nama_akun', 'Pendapatan Jasa Dokter')
            ->update(['nama_akun' => 'Pendapatan Jasa Konsultasi', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('coas')
            ->where('kode_akun', '412')
            ->where('nama_akun', 'Pendapatan Jasa Konsultasi')
            ->update(['nama_akun' => 'Pendapatan Jasa Dokter', 'updated_at' => now()]);
    }
};
