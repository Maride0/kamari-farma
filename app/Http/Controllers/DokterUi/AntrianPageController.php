<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Rme;
use App\Models\VisitRegistration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AntrianPageController extends Controller
{
    public function index(Request $request): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $pendingStatuses = [Rme::STATUS_DRAFT, Rme::STATUS_CLAIMED];
        $at = CarbonImmutable::now(config('app.timezone'));
        $today = $at->toDateString();

        $query = Rme::with(['pasien', 'visitRegistration'])
            ->whereIn('status_rme', $pendingStatuses)
            ->where('id_dokter', $dokter->id_dokter)
            ->where(function ($query) use ($at) {
                $query->where(function ($legacy) {
                    $legacy->whereDoesntHave('visitRegistration')
                        ->where('status_rme', Rme::STATUS_CLAIMED);
                })->orWhereHas('visitRegistration', function ($registration) use ($at) {
                    $registration->where('attendance_status', VisitRegistration::ATTENDANCE_ARRIVED)
                        ->whereIn('queue_status', [
                            VisitRegistration::QUEUE_WAITING,
                            VisitRegistration::QUEUE_CALLED,
                            VisitRegistration::QUEUE_IN_SERVICE,
                        ])
                        ->activeAt($at);
                });
            });

        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        if ($dateFrom) {
            $query->whereDate('tgl_kunjungan', '>=', $dateFrom);
        }

        if ($dateTo) {
            $query->whereDate('tgl_kunjungan', '<=', $dateTo);
        }

        $rmes = $query
            ->orderByDesc('tgl_kunjungan')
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

        $overdueQuery = Rme::whereIn('status_rme', $pendingStatuses)
            ->whereDate('tgl_kunjungan', '<', $today)
            ->where('id_dokter', $dokter->id_dokter);

        $overdueCount = (clone $overdueQuery)->count();
        $oldestOverdueDate = (clone $overdueQuery)->min('tgl_kunjungan');

        return view('dokter.ui.antrian', [
            'rmes' => $rmes,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'overdueCount' => $overdueCount,
            'oldestOverdueDate' => $oldestOverdueDate,
        ]);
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
