<?php

namespace App\Services;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\VisitRegistration;
use Carbon\CarbonInterface;

class VisitRegistrationCapacityService
{
    /** @return array{configured: bool, capacity: ?int, used: int, remaining: ?int, full: bool, exceeded: bool, warning: ?string} */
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
            // Informational only; reaching this estimate never prevents admission.
            'full' => $capacity !== null && $used >= $capacity,
            'exceeded' => $capacity !== null && $used > $capacity,
            'warning' => $capacity !== null && $used > $capacity
                ? 'Kapasitas estimasi sesi telah terlampaui.' : null,
        ];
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
