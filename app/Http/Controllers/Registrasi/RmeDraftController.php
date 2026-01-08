<?php

namespace App\Http\Controllers\Registrasi;

use App\Http\Controllers\Controller;
use App\Http\Requests\RmeDraftStoreRequest;
use App\Models\Pasien;
use App\Models\Rme;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class RmeDraftController extends Controller
{
    public function store(RmeDraftStoreRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $tglKunjungan = $payload['tanggal_kunjungan'] ?? now()->toDateString();
        $pasien = Pasien::whereKey($payload['pasien_id'])->first();
        if (! $pasien) {
            $pasienPayload = $payload['pasien'];
            $pasien = Pasien::create([
                'id_pasien' => $payload['pasien_id'],
                'nama_pasien' => $pasienPayload['nama_pasien'] ?? $payload['pasien_id'],
                'no_rm' => $pasienPayload['no_rm'],
                'tgl_lahir' => $pasienPayload['tgl_lahir'],
                'jenis_kelamin' => $pasienPayload['jenis_kelamin'],
                'alamat' => $pasienPayload['alamat'] ?? null,
                'no_telp' => $pasienPayload['no_telp'] ?? null,
            ]);
        }

        $rme = Rme::create([
            'id_rme' => $this->generateId('RME'),
            'id_pasien' => $pasien->id_pasien,
            'id_dokter' => null,
            'tgl_kunjungan' => $tglKunjungan,
            'status_rme' => 'draft',
        ]);

        return response()->json(['data' => $rme], 201);
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }
}
