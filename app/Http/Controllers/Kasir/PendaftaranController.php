<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Services\RmeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationService;
use Illuminate\View\View;
use RuntimeException;

class PendaftaranController extends Controller
{
    public function index(Request $request, DoctorScheduleService $schedules): View
    {
        $at = $schedules->now();
        $today = $at->toDateString();

        $pasiens = Pasien::query()
            ->orderBy('nama_pasien')
            ->get();

        $dokters = Dokter::query()
            ->with(['user', 'practiceSchedules'])
            ->select('id_dokter', 'user_id', 'jadwal_praktek')
            ->orderBy('id_dokter')
            ->get();

        $drafts = Rme::query()
            ->with(['pasien', 'dokter.user'])
            ->where('status_rme', 'draft')
            ->whereDate('tgl_kunjungan', $today)
            ->orderBy('registered_at')
            ->orderBy('id_rme')
            ->get();

        $scheduleRows = $dokters->map(fn ($doctor) => [
            'doctor' => $doctor, 'intervals' => $schedules->today($doctor, $at),
            'current' => $schedules->currentInterval($doctor, $at),
        ]);
        $onDuty = $scheduleRows->filter(fn ($row) => $row['current'] !== null);

        return view('kasir.pendaftaran', compact('pasiens', 'dokters', 'drafts', 'today', 'at', 'schedules', 'scheduleRows', 'onDuty'));
    }

    public function store(Request $request, VisitRegistrationService $registration): RedirectResponse
    {
        $payload = $request->validate([
            'id_pasien' => ['required', 'string', 'exists:pasiens,id_pasien'],
            'id_dokter' => ['required', 'string', 'exists:dokters,id_dokter'],
            'keluhan' => ['nullable', 'string', 'max:255'],
        ]);

        $registration->register($request->user(), $payload['id_pasien'], $payload['id_dokter'], $payload['keluhan'] ?? null);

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
}
