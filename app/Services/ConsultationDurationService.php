<?php

namespace App\Services;

use App\Models\Rme;
use App\Models\VisitRegistration;

/** Read-only presentation data; estimates never control the examination lifecycle. */
class ConsultationDurationService
{
    public function describe(Rme $rme): ?array
    {
        $registration = $rme->visitRegistration;
        if (! $registration?->started_at) {
            return null;
        }

        $now = now();
        $running = $rme->status_rme === Rme::STATUS_CLAIMED
            && $registration->queue_status === VisitRegistration::QUEUE_IN_SERVICE;
        // Completed visits never resume a live clock, even if their end time is missing.
        $end = $running ? $now : $registration->completed_at;
        $elapsed = $end ? max(0, (int) $registration->started_at->diffInSeconds($end)) : null;
        $minutes = $rme->dokter?->standard_service_duration_minutes;
        $estimate = $minutes && $minutes > 0 ? (int) $minutes : null;
        $remaining = $estimate !== null && $elapsed !== null ? $estimate * 60 - $elapsed : null;
        $state = 'normal';
        if ($estimate && $elapsed !== null) {
            $state = $elapsed >= $estimate * 60 ? 'exceeded'
                : ($elapsed * 5 >= $estimate * 60 * 4 ? 'approaching' : 'normal');
        }

        return [
            'started_at' => $registration->started_at->toIso8601String(),
            'server_now' => $now->toIso8601String(),
            'elapsed_seconds' => $elapsed,
            'estimate_minutes' => $estimate,
            'remaining_seconds' => $remaining,
            'countdown_display' => $remaining !== null ? $this->formatCountdown($remaining) : null,
            'running' => $running,
            'state' => $state,
        ];
    }
    private function formatCountdown(int $seconds): string
    {
        $absolute = abs($seconds);
        $hours = intdiv($absolute, 3600);
        $minutes = intdiv($absolute % 3600, 60);
        $clock = $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, $minutes, $absolute % 60)
            : sprintf('%02d:%02d', $minutes, $absolute % 60);

        return ($seconds < 0 ? '-' : '').$clock;
    }
}
