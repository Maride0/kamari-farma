<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\RmeService;
use App\Services\VisitRegistrationCapacityService;
use App\Services\VisitRegistrationQueueService;
use App\Services\VisitRegistrationRecordService;
use App\Services\VisitRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class PendaftaranController extends Controller
{
    public function index(Request $request, DoctorScheduleService $schedules, VisitRegistrationCapacityService $capacity): View
    {
        $at = $schedules->now();
        $today = $at->toDateString();

        $pasiens = Pasien::query()
            ->orderBy('nama_pasien')
            ->get();

        $dokters = Dokter::query()
            ->with(['user', 'practiceSchedules'])
            ->select('id_dokter', 'user_id', 'jadwal_praktek', 'standard_service_duration_minutes')
            ->orderBy('id_dokter')
            ->get();

        $scheduleRows = $dokters->map(function ($doctor) use ($schedules, $capacity, $at) {
            $intervals = collect($schedules->today($doctor, $at))->map(function (array $interval) use ($doctor, $capacity) {
                [$start, $end] = $capacity->occurrenceBounds($interval['schedule_id'], $interval['start'], $interval['start'], $interval['end']);

                return $interval + [
                    'start' => $start,
                    'end' => $end,
                    'capacity' => $capacity->describe($doctor, $interval['schedule_id'], $start, $end),
                ];
            })->all();
            $current = $schedules->currentInterval($doctor, $at);
            if ($current !== null) {
                [$start, $end] = $capacity->occurrenceBounds($current['schedule_id'], $current['start'], $current['start'], $current['end']);
                $current['start'] = $start;
                $current['end'] = $end;
                $current['capacity'] = $capacity->describe($doctor, $current['schedule_id'], $start, $end);
            }

            return ['doctor' => $doctor, 'intervals' => $intervals, 'current' => $current];
        });
        $onDuty = $scheduleRows->filter(fn ($row) => $row['current'] !== null);

        return view('kasir.pendaftaran', compact('pasiens', 'dokters', 'today', 'at', 'schedules', 'scheduleRows', 'onDuty'));
    }

    public function store(Request $request, VisitRegistrationService $registration): RedirectResponse
    {
        $payload = $request->validate([
            'id_pasien' => ['required', 'string', 'exists:pasiens,id_pasien'],
            'id_dokter' => ['required', 'string', 'exists:dokters,id_dokter'],
            'keluhan_awal' => ['nullable', 'string', 'max:255'],
        ]);

        $registration->register($request->user(), $payload['id_pasien'], $payload['id_dokter'], $payload['keluhan_awal'] ?? null);

        return redirect()
            ->route('kasir.pendaftaran.index')
            ->with('success', 'Pendaftaran berhasil dibuat.');
    }

    public function sessions(Request $request, DoctorScheduleService $schedules, VisitRegistrationCapacityService $capacity): JsonResponse
    {
        $payload = $request->validate([
            'id_dokter' => ['required', 'string', 'exists:dokters,id_dokter'],
            'service_date' => ['required', 'date'],
        ]);
        $doctor = Dokter::with(['user', 'practiceSchedules'])->whereKey($payload['id_dokter'])->firstOrFail();
        $sessions = $schedules->sessionsForDate($doctor, $payload['service_date']);

        return response()->json([
            'data' => collect($sessions)->map(function (array $session) use ($doctor, $capacity) {
                [$start, $end] = $capacity->occurrenceBounds($session['schedule_id'], $session['start'], $session['start'], $session['end']);
                $availability = $capacity->describe($doctor, $session['schedule_id'], $start, $end);
                $label = $start->format('H:i').'–'.$end->format('H:i');
                if (! $start->isSameDay($end)) {
                    $label .= ' (+1 hari)';
                }

                return [
                    'schedule_id' => $session['schedule_id'],
                    'label' => $label,
                    'capacity' => $availability,
                ];
            })->values(),
        ]);
    }

    public function storeReservation(Request $request, VisitRegistrationRecordService $registrations): RedirectResponse
    {
        $payload = $request->validate([
            'id_pasien' => ['sometimes', 'string', 'exists:pasiens,id_pasien'],
            'id_dokter' => ['sometimes', 'string', 'exists:dokters,id_dokter'],
            'reservation_id_pasien' => ['required_without:id_pasien', 'string', 'exists:pasiens,id_pasien'],
            'reservation_id_dokter' => ['required_without:id_dokter', 'string', 'exists:dokters,id_dokter'],
            'keluhan_awal' => ['nullable', 'string', 'max:255'],
            'service_date' => ['required', 'date'],
            'doctor_practice_schedule_id' => ['required', 'integer', 'exists:doctor_practice_schedules,id'],
        ]);
        $registration = $registrations->create(
            $payload['reservation_id_pasien'] ?? $payload['id_pasien'],
            $payload['reservation_id_dokter'] ?? $payload['id_dokter'],
            (int) $payload['doctor_practice_schedule_id'],
            $payload['service_date'],
            VisitRegistration::SOURCE_RESERVATION,
            CarbonImmutable::now(config('app.timezone')),
            $payload['keluhan_awal'] ?? null,
        );

        return redirect()
            ->route('kasir.pendaftaran.index')
            ->with('reservation_success', [
                'id_registrasi' => $registration->id_registrasi,
                'queue_number' => $registration->queue_number,
                'doctor' => $registration->dokter?->user?->name ?? $registration->id_dokter,
                'service_date' => $registration->service_date->format('d-m-Y'),
                'session' => $registration->session_start_at->format('H:i').'–'.$registration->session_end_at->format('H:i'),
            ]);
    }

    public function checkIn(VisitRegistration $registration, VisitRegistrationQueueService $queue): RedirectResponse
    {
        $queue->checkIn($registration);

        return back()->with('success', 'Pasien berhasil ditandai hadir dan RME dibuat.');
    }

    public function callRegistration(VisitRegistration $registration, VisitRegistrationQueueService $queue): RedirectResponse
    {
        $queue->call($registration);

        return back()->with('success', 'Pasien dipanggil.');
    }

    public function skipRegistration(VisitRegistration $registration, VisitRegistrationQueueService $queue): RedirectResponse
    {
        $queue->skip($registration);

        return back()->with('success', 'Pasien dilewati sementara.');
    }

    public function requeueRegistration(VisitRegistration $registration, VisitRegistrationQueueService $queue): RedirectResponse
    {
        $queue->requeue($registration);

        return back()->with('success', 'Pasien dimasukkan kembali ke antrean.');
    }

    public function cancelRegistration(
        VisitRegistration $registration,
        VisitRegistrationQueueService $queue,
        RmeService $rmeService,
    ): RedirectResponse {
        try {
            $queue->assertCancellationEligible($registration);
            $registration->load('rme');
            if ($registration->rme) {
                if ($registration->rme->status_rme !== Rme::STATUS_DRAFT) {
                    throw new RuntimeException('Kunjungan dengan RME yang sudah dimulai tidak dapat dibatalkan oleh kasir.');
                }
                $rmeService->cancel($registration->rme, request()->user(), true);
            } else {
                $queue->cancel($registration);
            }
        } catch (RuntimeException $e) {
            return back()->withErrors(['registration' => $e->getMessage()]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()
            ->route('kasir.pendaftaran.index')
            ->with('success', 'Kunjungan berhasil dibatalkan.');
    }

    public function cancel(Rme $rme, RmeService $service): RedirectResponse
    {
        try {
            if (! $rme->visitRegistration) {
                throw new RuntimeException('Kunjungan tanpa reservasi aktif tidak dapat dibatalkan dari antrean.');
            }
            app(VisitRegistrationQueueService::class)->assertCancellationEligible($rme->visitRegistration);
            $service->cancel($rme, request()->user(), true);
        } catch (RuntimeException $e) {
            return back()->withErrors(['rme' => $e->getMessage()]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()
            ->route('kasir.pendaftaran.index')
            ->with('success', 'Kunjungan berhasil dibatalkan.');
    }
}
