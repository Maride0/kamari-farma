<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Rme;
use App\Services\DoctorDashboardAnalyticsService;
use Illuminate\View\View;

class DashboardPageController extends Controller
{
    public function index(DoctorDashboardAnalyticsService $analytics): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $today = now()->toDateString();

        $queueQuery = Rme::with('pasien')
            ->where('status_rme', Rme::STATUS_DRAFT)
            ->whereDate('tgl_kunjungan', $today)
            ->where('id_dokter', $dokter->id_dokter)
            ->orderBy('created_at');

        $todayQueueCount = (clone $queueQuery)->count();
        $queueItems = (clone $queueQuery)->limit(8)->get();

        $inProgressCount = Rme::where('status_rme', Rme::STATUS_CLAIMED)
            ->whereDate('tgl_kunjungan', $today)
            ->where('id_dokter', $dokter->id_dokter)
            ->count();

        $completedCount = Rme::where('status_rme', Rme::STATUS_FINAL)
            ->whereDate('tgl_kunjungan', $today)
            ->where('id_dokter', $dokter->id_dokter)
            ->count();

        $finalEResepCount = EResep::where('status_eresep', 'final')
            ->whereDate('tgl_eresep', $today)
            ->whereHas('rme', function ($query) use ($dokter) {
                $query->where('id_dokter', $dokter->id_dokter);
            })
            ->count();

        return view('dokter.ui.dashboard', [
            'todayLabel' => now()->format('d M Y'),
            'todayQueueCount' => $todayQueueCount,
            'inProgressCount' => $inProgressCount,
            'completedCount' => $completedCount,
            'finalEResepCount' => $finalEResepCount,
            'queueItems' => $queueItems,
            'nextPatient' => $queueItems->first(),
            'analytics' => $analytics->forDoctor($dokter),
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
