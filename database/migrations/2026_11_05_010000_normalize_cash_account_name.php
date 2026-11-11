<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Metadata only: preserve timestamps, custom names and every financial snapshot.
        DB::table('coas')->where('kode_akun', '111')
            ->where('nama_akun', 'Kas / Bank')->where('tipe', 'aset')
            ->update(['nama_akun' => 'Kas']);
    }

    public function down(): void
    {
        // No provenance: never rename a potentially customized or pre-existing Kas account.
    }
};
