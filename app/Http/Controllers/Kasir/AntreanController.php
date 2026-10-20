<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationQueueService;
use Illuminate\View\View;

class AntreanController extends Controller
{
    public function index(DoctorScheduleService $schedules, VisitRegistrationQueueService $queue): View
    {
        $at = $schedules->now();
        $today = $at->toDateString();
        $reservations = VisitRegistration::query()
            ->with(['pasien', 'dokter.user', 'rme'])
            ->whereIn('queue_status', VisitRegistration::ACTIVE_QUEUE_STATUSES)
            ->where(function ($query) use ($today, $at) {
                $query->whereDate('service_date', '>=', $today)
                    ->orWhere('session_end_at', '>=', $at->startOfDay());
            })
            ->orderBy('service_date')
            ->orderBy('session_start_at')
            ->orderByRaw('COALESCE(queue_positioned_at, reserved_at, checked_in_at, created_at) asc')
            ->orderBy('queue_number')
            ->orderBy('id_registrasi')
            ->limit(50)
            ->get();

        // Queue numbers are scoped to this exact doctor/date/session occurrence;
        // grouping uses the same stored snapshot identity and never renumbers rows.
        $reservationGroups = $reservations
            ->groupBy(function (VisitRegistration $registration): string {
                return implode('|', [
                    $registration->id_dokter,
                    $registration->service_date->toDateString(),
                    $registration->session_start_at->format('Y-m-d H:i:s'),
                    $registration->session_end_at->format('Y-m-d H:i:s'),
                ]);
            })
            ->sortBy(function ($group): string {
                $registration = $group->first();
                return implode('|', [
                    $registration->service_date->toDateString(),
                    $registration->session_start_at->format('Y-m-d H:i:s'),
                    $registration->dokter?->user?->name ?? $registration->id_dokter,
                    $registration->id_dokter,
                ]);
            });

        $callableRegistrationIds = $queue->callableRegistrationIds($reservations);

        return view('kasir.antrean', compact('reservations', 'reservationGroups', 'callableRegistrationIds', 'at'));
    }
}
