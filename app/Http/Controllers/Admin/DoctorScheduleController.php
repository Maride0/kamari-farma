<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Services\DoctorScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DoctorScheduleController extends Controller
{
    public function overview(Request $request, DoctorScheduleService $schedules): View
    {
        $search = trim((string) $request->query('q', ''));
        $dokters = Dokter::with('user', 'practiceSchedules')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($builder) use ($search) {
                    $builder->where('id_dokter', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($userQuery) use ($search) {
                            $userQuery->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                });
            })
            ->orderBy('id_dokter')
            ->get();

        return view('admin.schedules.index', compact('dokters', 'search', 'schedules'));
    }

    public function create(DoctorScheduleService $schedules): View
    {
        $dokters = Dokter::with('user', 'practiceSchedules')->orderBy('id_dokter')->get();

        return view('admin.schedules.create', compact('dokters', 'schedules'));
    }

    public function storeBatch(Request $request, DoctorScheduleService $schedules): RedirectResponse
    {
        $doctorId = $request->input('id_dokter');
        $rowsByDay = (array) $request->input('schedules', []);
        $rows = [];

        foreach ($rowsByDay as $weekday => $dayRows) {
            foreach ((array) $dayRows as $row) {
                $start = trim((string) ($row['start_time'] ?? ''));
                $end = trim((string) ($row['end_time'] ?? ''));
                if ($start === '' && $end === '') {
                    continue;
                }
                $rows[] = [
                    'weekday' => (int) $weekday,
                    'start_time' => $start,
                    'end_time' => $end,
                ];
            }
        }

        if ($doctorId === null || $doctorId === '' || $rows === []) {
            throw ValidationException::withMessages([
                'schedules' => 'Pilih dokter dan tambahkan minimal satu jam praktik.',
            ]);
        }

        $dokter = Dokter::whereKey($doctorId)->firstOrFail();
        DB::transaction(function () use ($dokter, $rows, $schedules): void {
            foreach ($rows as $row) {
                $schedules->save($dokter, $row);
            }
        });

        return redirect()
            ->route('admin.schedules.index')
            ->with('success', 'Jadwal praktik ditambahkan.');
    }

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
