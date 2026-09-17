<?php

namespace App\Services\Kasir;

use App\Models\Pasien;
use Illuminate\Support\Facades\DB;

class PasienService
{
    public function create(array $validated): Pasien
    {
        return DB::transaction(function () use ($validated) {
            $idPasien = $this->nextSequence('PSN', 'id_pasien');
            $noRm = $validated['no_rm'] ?? $this->nextSequence('RM', 'no_rm');

            return Pasien::create([
                'id_pasien' => $idPasien,
                'no_rm' => $noRm,
                'nama_pasien' => $validated['nama_pasien'],
                'nik' => $validated['nik'] ?? null,
                'tgl_lahir' => $validated['tgl_lahir'],
                'jenis_kelamin' => $validated['jenis_kelamin'],
                'alamat' => $validated['alamat'] ?? null,
                'no_telp' => $validated['no_telp'] ?? null,
                'alergi' => $validated['alergi'] ?? null,
            ]);
        });
    }

    public function update(Pasien $pasien, array $validated): Pasien
    {
        $updates = [
            'nama_pasien' => $validated['nama_pasien'],
            'nik' => $validated['nik'] ?? null,
            'tgl_lahir' => $validated['tgl_lahir'],
            'jenis_kelamin' => $validated['jenis_kelamin'],
            'alamat' => $validated['alamat'] ?? null,
            'no_telp' => $validated['no_telp'] ?? null,
        ];

        if (array_key_exists('alergi', $validated)) {
            $updates['alergi'] = $validated['alergi'];
        }

        $pasien->update($updates);

        return $pasien;
    }

    private function nextSequence(string $prefix, string $column): string
    {
        $existing = Pasien::query()
            ->where($column, 'like', $prefix . '%')
            ->lockForUpdate()
            ->pluck($column);

        $max = 0;
        foreach ($existing as $value) {
            $suffix = substr($value, strlen($prefix));
            if ($suffix !== '' && ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }

        $next = $max + 1;

        return $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }
}
