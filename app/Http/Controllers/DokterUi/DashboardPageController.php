<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Rme;
use Illuminate\View\View;

class DashboardPageController extends Controller
{
    public function index(): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        $today = now()->toDateString();

        $queueQuery = Rme::with('pasien')
            ->where('status_rme', 'draft')
            ->whereDate('tgl_kunjungan', $today)
            ->orderBy('created_at');

        $todayQueueCount = (clone $queueQuery)->count();
        $queueItems = (clone $queueQuery)->limit(8)->get();

        $inProgressCount = Rme::where('status_rme', 'claimed')
            ->whereDate('tgl_kunjungan', $today)
            ->where('id_dokter', $dokter->id_dokter)
            ->count();

        $completedCount = Rme::where('status_rme', 'final')
            ->whereDate('tgl_kunjungan', $today)
            ->count();

        $finalEResepCount = EResep::where('status_eresep', 'final')
            ->whereDate('tgl_eresep', $today)
            ->count();

        return view('dokter.ui.dashboard', [
            'todayLabel' => now()->format('d M Y'),
            'todayQueueCount' => $todayQueueCount,
            'inProgressCount' => $inProgressCount,
            'completedCount' => $completedCount,
            'finalEResepCount' => $finalEResepCount,
            'queueItems' => $queueItems,
            'nextPatient' => $queueItems->first(),
        ]);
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
