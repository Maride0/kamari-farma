<?php

namespace App\Http\Controllers\Dokter;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Rme;
use Illuminate\Http\JsonResponse;

class AntrianController extends Controller
{
    public function index(): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Dokter tidak ditemukan.'], 403);
        }

        $today = now()->toDateString();

        $rmes = Rme::with('pasien')
            ->where('status_rme', 'draft')
            ->whereDate('tgl_kunjungan', $today)
            ->orderBy('created_at')
            ->get();

        $data = $rmes->map(function (Rme $rme) {
            $pasien = $rme->pasien;
            $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien;

            return [
                'rme_id' => $rme->id_rme,
                'pasien_id' => $pasien?->id_pasien,
                'waktu_daftar' => $rme->created_at,
                'pasien' => [
                    'id' => $pasien?->id_pasien,
                    'nama_pasien' => $pasien?->nama_pasien,
                    'display_name' => $displayName,
                    'phone' => $pasien?->phone,
                ],
                'status' => $rme->status_rme,
            ];
        });

        return response()->json(['data' => $data]);
    }

    private function currentDokter(): ?Dokter
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        return Dokter::where('user_id', $user->id)->first();
    }
}
