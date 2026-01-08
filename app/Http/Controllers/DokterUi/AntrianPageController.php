<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Rme;
use Illuminate\View\View;

class AntrianPageController extends Controller
{
    public function index(): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        $today = now()->toDateString();

        $rmes = Rme::with('pasien')
            ->where('status_rme', 'draft')
            ->whereDate('tgl_kunjungan', $today)
            ->orderBy('created_at')
            ->get();

        return view('dokter.ui.antrian', [
            'rmes' => $rmes,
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
