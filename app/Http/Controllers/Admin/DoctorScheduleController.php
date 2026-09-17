<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Services\DoctorScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DoctorScheduleController extends Controller
{
    public function index(Dokter $dokter, DoctorScheduleService $schedules): View
    {
        $dokter->load('user', 'practiceSchedules');

        return view('admin.dokter.schedules', compact('dokter', 'schedules'));
    }

    public function store(Request $request, Dokter $dokter, DoctorScheduleService $schedules): RedirectResponse
    {
        $schedules->save($dokter, $request->only('weekday', 'start_time', 'end_time'));

        return back()->with('success', 'Jadwal praktik ditambahkan.');
    }

    public function update(Request $request, Dokter $dokter, int $schedule, DoctorScheduleService $schedules): RedirectResponse
    {
        $schedules->save($dokter, $request->only('weekday', 'start_time', 'end_time'), $schedule);

        return back()->with('success', 'Jadwal praktik diperbarui.');
    }

    public function destroy(Dokter $dokter, int $schedule, DoctorScheduleService $schedules): RedirectResponse
    {
        $schedules->remove($dokter, $schedule);

        return back()->with('success', 'Jadwal praktik dihapus.');
    }
}
