<?php

namespace App\Http\Controllers\Dokter;

use App\Http\Controllers\Controller;
use App\Http\Requests\RmeDraftRequest;
use App\Http\Requests\RmeFinalizeRequest;
use App\Models\Dokter;
use App\Models\Rme;
use App\Services\EResepService;
use App\Services\RmeService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class RmeController extends Controller
{
    public function show(Rme $rme): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            return response()->json(['message' => 'RME bukan milik dokter ini.'], 403);
        }

        $rme->load('pasien', 'eResep');

        return response()->json([
            'data' => [
                'id_rme' => $rme->id_rme,
                'pasien' => [
                    'id_pasien' => $rme->pasien?->id_pasien,
                    'nama_pasien' => $rme->pasien?->nama_pasien ?? $rme->pasien?->id_pasien,
                    'no_rm' => $rme->pasien?->no_rm,
                    'tgl_lahir' => $rme->pasien?->tgl_lahir,
                    'phone' => $rme->pasien?->phone,
                ],
                'tgl_kunjungan' => $rme->tgl_kunjungan,
                'keluhan' => $rme->keluhan,
                'pemeriksaan' => $rme->pemeriksaan,
                'catatan_tambahan' => $rme->catatan_tambahan,
                'diagnosis' => $rme->diagnosis,
                'tindakan' => $rme->tindakan,
                'status_rme' => $rme->status_rme,
                'id_eresep' => $rme->eResep?->id_eresep,
            ],
        ]);
    }

    public function update(RmeDraftRequest $request, Rme $rme, RmeService $service): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        $payload = $request->validated();
        if (isset($payload['tanggal_kunjungan']) && ! isset($payload['tgl_kunjungan'])) {
            $payload['tgl_kunjungan'] = $payload['tanggal_kunjungan'];
        }

        try {
            $updated = $service->updateDraft($rme, $dokter, $payload);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $updated]);
    }

    public function finalize(RmeFinalizeRequest $request, Rme $rme, RmeService $service): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        $payload = $request->validated();
        if (isset($payload['tanggal_kunjungan']) && ! isset($payload['tgl_kunjungan'])) {
            $payload['tgl_kunjungan'] = $payload['tanggal_kunjungan'];
        }

        try {
            $service->updateDraft($rme, $dokter, $payload);
            $updated = $service->finalize($rme, $dokter);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $updated]);
    }

    public function claim(Rme $rme, RmeService $service): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        try {
            $updated = $service->claim($rme, $dokter);
        } catch (RuntimeException $e) {
            $status = str_contains($e->getMessage(), 'dokter lain') ? 403 : 422;
            return response()->json(['message' => $e->getMessage()], $status);
        }

        return response()->json(['data' => $updated]);
    }

    public function createEResep(Rme $rme, EResepService $service): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        try {
            $eresep = $service->createFromFinalRme($rme, $dokter);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $eresep]);
    }

    private function currentDokter(): ?Dokter
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        return $user->dokter;
    }
}
