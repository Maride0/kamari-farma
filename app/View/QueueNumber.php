<?php

namespace App\View;

use App\Models\DoctorPracticeSchedule;
use App\Models\VisitRegistration;
use Carbon\CarbonImmutable;

/** Request-local display codes; never used to allocate or order queues. */
final class QueueNumber
{
    private array $codes = [];

    public static function forRegistrations(iterable $registrations, ?string $resultId = null): self
    {
        $formatter = new self;
        $registrations = collect($registrations)->filter()->keyBy('id_registrasi');
        if ($resultId !== null && ! $registrations->has($resultId)) {
            $result = VisitRegistration::find($resultId);
            if ($result) {
                $registrations->put($resultId, $result);
            }
        }
        $scopes = $registrations->filter(fn ($row) => $row->id_dokter && $row->service_date)
            ->groupBy(fn ($row) => $row->id_dokter.'|'.$row->service_date->toDateString());
        if ($scopes->isEmpty()) {
            return $formatter;
        }

        $schedules = DoctorPracticeSchedule::whereIn('id_dokter', $registrations->pluck('id_dokter')->unique())->get()->groupBy('id_dokter');
        // Include hidden, completed and cancelled rows: list filters must not relabel a session.
        $occurrences = VisitRegistration::query()->where(function ($query) use ($scopes) {
            foreach ($scopes as $rows) {
                $first = $rows->first();
                $query->orWhere(fn ($scope) => $scope->where('id_dokter', $first->id_dokter)
                    ->whereDate('service_date', $first->service_date->toDateString()));
            }
        })->get()->groupBy(fn ($row) => $row->id_dokter.'|'.$row->service_date->toDateString());

        foreach ($scopes as $scope => $rows) {
            $first = $rows->first();
            $sessions = [];
            $savedScheduleIds = [];
            foreach ($occurrences->get($scope, collect()) as $row) {
                if (! $row->session_start_at || ! $row->session_end_at) {
                    continue;
                }
                $sessions[self::sessionKey($row)] = [
                    $row->session_start_at->timestamp, $row->session_end_at->timestamp,
                    (int) $row->doctor_practice_schedule_id,
                ];
                $savedScheduleIds[(int) $row->doctor_practice_schedule_id] = true;
            }
            $date = CarbonImmutable::parse($first->service_date->toDateString(), config('app.timezone'));
            foreach ($schedules->get($first->id_dokter, collect()) as $schedule) {
                if ($schedule->weekday !== $date->dayOfWeekIso || isset($savedScheduleIds[$schedule->id])) {
                    continue;
                }
                $start = $date->setTimeFromTimeString($schedule->start_time);
                $end = $date->setTimeFromTimeString($schedule->end_time);
                if ($end <= $start) {
                    $end = $end->addDay();
                }
                $sessions[$schedule->id.'|'.$start->timestamp.'|'.$end->timestamp] = [$start->timestamp, $end->timestamp, $schedule->id];
            }
            uasort($sessions, fn ($a, $b) => $a <=> $b);
            $letters = [];
            foreach (array_keys($sessions) as $index => $key) {
                $letters[$key] = self::letter($index);
            }
            foreach ($rows as $row) {
                $letter = $letters[self::sessionKey($row)] ?? null;
                $prefix = self::doctorPrefix($row->id_dokter);
                // Do not invent a doctor/session identity for malformed legacy records.
                $formatter->codes[$row->id_registrasi] = ($prefix && $letter ? $prefix.$letter : '').self::pad($row->queue_number);
            }
        }

        return $formatter;
    }

    public function format(VisitRegistration $registration): string
    {
        return $this->formatId($registration->id_registrasi, $registration->queue_number);
    }

    public function formatId(string $registrationId, int $fallbackNumber): string
    {
        return $this->codes[$registrationId] ?? self::pad($fallbackNumber);
    }

    public static function pad(int $number): string
    {
        return str_pad((string) $number, 3, '0', STR_PAD_LEFT);
    }

    private static function sessionKey(VisitRegistration $row): string
    {
        return (int) $row->doctor_practice_schedule_id.'|'.$row->session_start_at?->timestamp.'|'.$row->session_end_at?->timestamp;
    }

    private static function doctorPrefix(string $doctorId): ?string
    {
        return preg_match('/^DKT([0-9]+)$/', $doctorId, $match)
            ? 'D'.str_pad(ltrim($match[1], '0') ?: '0', 2, '0', STR_PAD_LEFT)
            : null;
    }

    private static function letter(int $index): string
    {
        $letter = '';
        do {
            $letter = chr(65 + $index % 26).$letter;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);

        return $letter;
    }
}
