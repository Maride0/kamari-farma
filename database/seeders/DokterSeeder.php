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
        $user = User::where('email', 'dokter@kamari.test')->first();
        if (! $user) {
            return;
        }

        $payload = [
            'user_id' => $user->id,
        ];

        if (Schema::hasColumn('dokters', 'nomor_str')) {
            $payload['nomor_str'] = null;
        }
        if (Schema::hasColumn('dokters', 'nomor_izin_praktik')) {
            $payload['nomor_izin_praktik'] = null;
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

        $dokter = Dokter::where('user_id', $user->id)->first();
        if ($dokter) {
            $dokter->fill($payload);
            $dokter->save();
            return;
        }

        if (Schema::hasColumn('dokters', 'id_dokter')) {
            $payload['id_dokter'] = $this->generateDokterId();
        }

        Dokter::create($payload);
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
