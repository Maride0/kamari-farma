<?php

namespace Database\Seeders;

use App\Models\Dokter;
use App\Models\User;
use Illuminate\Database\Seeder;

class DokterSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::where('email', 'dokter@kamari.test')->first();
        if (! $user) {
            return;
        }

        Dokter::updateOrCreate(
            ['user_id' => $user->id],
            [
                'id_dokter' => 'DKT001',
                'nomor_str' => null,
                'nomor_izin_praktik' => null,
                'spesialisasi' => 'umum',
                'jadwal_praktek' => null,
            ]
        );
    }
}
