<?php

namespace App\Http\Controllers\Dokter;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Rme;
use App\Models\VisitRegistration;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class AntrianController extends Controller
{
    public function index(): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        $at = CarbonImmutable::now(config('app.timezone'));
        $today = $at->toDateString();

        $rmes = Rme::with(['pasien', 'visitRegistration'])
            ->where('status_rme', 'draft')
            ->whereDate('tgl_kunjungan', $today)
            ->where('id_dokter', $dokter->id_dokter)
            ->whereHas('visitRegistration', function ($registration) use ($at) {
                $registration->where('attendance_status', VisitRegistration::ATTENDANCE_ARRIVED)
                    ->whereIn('queue_status', [
                        VisitRegistration::QUEUE_WAITING,
                        VisitRegistration::QUEUE_CALLED,
                        VisitRegistration::QUEUE_IN_SERVICE,
                    ])
                    ->activeAt($at, false);
            })
            ->orderBy('created_at')
            ->get()
            ->sortBy(function (Rme $rme) {
                $registration = $rme->visitRegistration;
                $positionedAt = $registration?->queue_positioned_at
                    ?? $registration?->reserved_at
                    ?? $registration?->checked_in_at
                    ?? $rme->created_at;

                return [
                    $positionedAt?->timestamp ?? 0,
                    $registration?->queue_number ?? PHP_INT_MAX,
                    $rme->id_rme,
                ];
            })
            ->values();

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

        return $user->dokter;
    }
}
