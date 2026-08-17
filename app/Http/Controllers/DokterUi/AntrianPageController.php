<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Rme;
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

        $query = Rme::with('pasien')
            ->whereIn('status_rme', $pendingStatuses)
            ->where('id_dokter', $dokter->id_dokter);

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
            ->get();

        $today = now()->toDateString();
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
