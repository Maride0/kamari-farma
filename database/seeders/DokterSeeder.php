<?php

namespace Database\Seeders;

use App\Models\Dokter;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class DokterSeeder extends Seeder
{
    public function run(): void
    {
        $doctors = [
            [
                'id_dokter' => 'DKT001',
                'email' => 'dokter@gmail.com',
                'nomor_str' => '3211101123456789',
                'nomor_izin_praktik' => '5032411123456789',
            ],
            [
                'id_dokter' => 'DKT002',
                'email' => 'raka@gmail.com',
                'nomor_str' => '3211101987654321',
                'nomor_izin_praktik' => '5032411987654321',
            ],
            [
                'id_dokter' => 'DKT003',
                'email' => 'alya@gmail.com',
                'nomor_str' => '3111100123456789',
                'nomor_izin_praktik' => '503/127/SIP-DU/DPMPTSP/2026',
            ],
        ];

        foreach ($doctors as $doctor) {
            $user = User::where('email', $doctor['email'])->first();
            if (! $user) {
                continue;
            }

            $payload = ['user_id' => $user->id];
            if (Schema::hasColumn('dokters', 'standard_service_duration_minutes')) {
                $payload['standard_service_duration_minutes'] = 10;
            }
            if (Schema::hasColumn('dokters', 'nomor_str')) {
                $payload['nomor_str'] = $doctor['nomor_str'];
            }
            if (Schema::hasColumn('dokters', 'nomor_izin_praktik')) {
                $payload['nomor_izin_praktik'] = $doctor['nomor_izin_praktik'];
            }
            if (Schema::hasColumn('dokters', 'spesialisasi')) {
                $payload['spesialisasi'] = 'umum';
            }
            if (Schema::hasColumn('dokters', 'jadwal_praktek')) {
                $payload['jadwal_praktek'] = null;
            }
            if (Schema::hasColumn('dokters', 'persentase_fee')) {
                $payload['persentase_fee'] = null;
            }

            Dokter::updateOrCreate(['id_dokter' => $doctor['id_dokter']], $payload);
        }
    }

    private function generateDokterId(): string
    {
        $prefix = 'DKT';
        $lastId = Dokter::where('id_dokter', 'like', $prefix.'%')
            ->orderByDesc('id_dokter')
            ->value('id_dokter');

        $lastNumber = 0;
        if ($lastId && preg_match('/^DKT(\\d+)$/', $lastId, $matches)) {
            $lastNumber = (int) $matches[1];
        }

        $nextNumber = $lastNumber + 1;
        $nextId = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);

        while (Dokter::where('id_dokter', $nextId)->exists()) {
            $nextNumber++;
            $nextId = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
        }

        return $nextId;
    }
}
