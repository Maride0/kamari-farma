<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Services\RmeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

class PendaftaranController extends Controller
{
    public function index(Request $request): View
    {
        $today = now()->toDateString();

        $pasiens = Pasien::query()
            ->orderBy('nama_pasien')
            ->get();

        $dokters = Dokter::query()
            ->with(['user:id,name'])
            ->select('id_dokter', 'user_id', 'jadwal_praktek')
            ->orderBy('id_dokter')
            ->get();

        $drafts = Rme::query()
            ->with(['pasien', 'dokter.user'])
            ->where('status_rme', 'draft')
            ->whereDate('tgl_kunjungan', $today)
            ->orderByDesc('created_at')
            ->get();

        return view('kasir.pendaftaran', compact('pasiens', 'dokters', 'drafts', 'today'));
    }

    public function store(Request $request): RedirectResponse
    {
        $payload = $request->validate([
            'id_pasien' => ['required', 'string', 'exists:pasiens,id_pasien'],
            'id_dokter' => ['required', 'string', 'exists:dokters,id_dokter'],
            'tgl_kunjungan' => ['required', 'date'],
            'keluhan' => ['nullable', 'string', 'max:255'],
        ]);

        $idRme = $this->generateId();

        Rme::create([
            'id_rme' => $idRme,
            'id_pasien' => $payload['id_pasien'],
            'id_dokter' => $payload['id_dokter'],
            'tgl_kunjungan' => $payload['tgl_kunjungan'],
            'keluhan' => $payload['keluhan'],
            'status_rme' => 'draft',
        ]);

        return redirect()
            ->route('kasir.pendaftaran.index')
            ->with('success', 'Pendaftaran berhasil dibuat.');
    }

    public function cancel(Rme $rme, RmeService $service): RedirectResponse
    {
        try {
            $service->cancel($rme, request()->user());
        } catch (RuntimeException $e) {
            return back()->withErrors(['rme' => $e->getMessage()]);
        }

        return redirect()
            ->route('kasir.pendaftaran.index')
            ->with('success', 'Kunjungan berhasil dibatalkan.');
    }

    private function generateId(): string
    {
        do {
            $candidate = 'RME' . now()->format('YmdHis') . Str::upper(Str::random(4));
        } while (Rme::whereKey($candidate)->exists());

        return $candidate;
    }
}
