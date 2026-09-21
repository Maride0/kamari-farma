<?php

namespace App\Services;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\VisitRegistration;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class VisitRegistrationCapacityService
{
    public function activeOccurrenceFor(Dokter $doctor, CarbonInterface $at): ?VisitRegistration
    {
        return $doctor->visitRegistrations()
            ->whereIn('queue_status', VisitRegistration::ACTIVE_QUEUE_STATUSES)
            ->where('session_start_at', '<=', $at)
            ->where('session_end_at', '>', $at)
            ->orderBy('session_start_at')
            ->orderBy('queue_number')
            ->first();
    }

    public function occurrenceForScheduleDate(Dokter $doctor, int $scheduleId, CarbonInterface $serviceDate): ?VisitRegistration
    {
        return $doctor->visitRegistrations()
            ->where('doctor_practice_schedule_id', $scheduleId)
            ->whereDate('service_date', $serviceDate->toDateString())
            ->whereIn('queue_status', VisitRegistration::ACTIVE_QUEUE_STATUSES)
            ->whereNotNull('session_start_at')
            ->whereNotNull('session_end_at')
            ->orderBy('queue_number')
            ->orderBy('id_registrasi')
            ->first();
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    public function occurrenceBounds(int $scheduleId, CarbonInterface $serviceDate, CarbonInterface $proposedStart, CarbonInterface $proposedEnd): array
    {
        $existing = VisitRegistration::query()
            ->where('doctor_practice_schedule_id', $scheduleId)
            ->whereDate('service_date', $serviceDate->toDateString())
            ->whereIn('queue_status', [
                VisitRegistration::QUEUE_WAITING,
                VisitRegistration::QUEUE_CALLED,
                VisitRegistration::QUEUE_SKIPPED,
                VisitRegistration::QUEUE_IN_SERVICE,
                VisitRegistration::QUEUE_COMPLETED,
            ])
            ->whereNotNull('session_start_at')
            ->whereNotNull('session_end_at')
            ->orderBy('queue_number')
            ->orderBy('id_registrasi')
            ->first(['session_start_at', 'session_end_at']);

        return $existing
            ? [$existing->session_start_at, $existing->session_end_at]
            : [$proposedStart, $proposedEnd];
    }

    /** @return array{configured: bool, capacity: ?int, used: int, remaining: ?int, full: bool} */
    public function describe(Dokter $doctor, DoctorPracticeSchedule|int $schedule, CarbonInterface $start, CarbonInterface $end): array
    {
        $scheduleId = $schedule instanceof DoctorPracticeSchedule ? $schedule->getKey() : $schedule;
        $capacity = $this->capacity($doctor, $start, $end);
        $used = $this->used($doctor, $scheduleId, $start, $end);

        return [
            'configured' => $capacity !== null,
            'capacity' => $capacity,
            'used' => $used,
            'remaining' => $capacity === null ? null : max(0, $capacity - $used),
            'full' => $capacity !== null && $used >= $capacity,
        ];
    }

    public function assertAvailable(Dokter $doctor, DoctorPracticeSchedule|int $schedule, CarbonInterface $start, CarbonInterface $end): void
    {
        $availability = $this->describe($doctor, $schedule, $start, $end);
        if ($availability['full']) {
            throw ValidationException::withMessages([
                'registration' => 'Jadwal praktik dokter ini sudah mencapai kapasitas pasien.',
            ]);
        }
    }

    public function capacity(Dokter $doctor, CarbonInterface $start, CarbonInterface $end): ?int
    {
        $duration = $doctor->standard_service_duration_minutes;
        if ($duration === null || (int) $duration <= 0) {
            return null;
        }

        return intdiv($start->diffInMinutes($end), (int) $duration);
    }

    public function used(Dokter $doctor, DoctorPracticeSchedule|int $schedule, CarbonInterface $start, ?CarbonInterface $end = null): int
    {
        $scheduleId = $schedule instanceof DoctorPracticeSchedule ? $schedule->getKey() : $schedule;

        return VisitRegistration::query()
            ->where('id_dokter', $doctor->getKey())
            ->where('doctor_practice_schedule_id', $scheduleId)
            ->whereDate('service_date', $start->toDateString())
            ->when($end !== null, fn ($query) => $query
                ->where('session_start_at', $start)
                ->where('session_end_at', $end))
            ->whereIn('queue_status', [
                VisitRegistration::QUEUE_WAITING,
                VisitRegistration::QUEUE_CALLED,
                VisitRegistration::QUEUE_SKIPPED,
                VisitRegistration::QUEUE_IN_SERVICE,
                VisitRegistration::QUEUE_COMPLETED,
            ])
            ->count();
    }
}
