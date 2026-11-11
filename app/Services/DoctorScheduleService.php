<?php

namespace App\Services;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\VisitRegistration;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DoctorScheduleService
{
    public const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    public const CONFLICT_MESSAGE = 'Konflik sesi praktik tersimpan. Hubungi admin untuk menjadwal ulang atau menyesuaikan jadwal yang bertumpang tindih; reservasi lama tidak diubah otomatis.';

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'));
    }

    public function save(Dokter $doctor, array $input, ?int $scheduleId = null): DoctorPracticeSchedule
    {
        $data = Validator::make($input, [
            'weekday' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'different:start_time'],
        ], [
            'weekday.*' => 'Pilih hari praktik yang valid.',
            'start_time.*' => 'Jam mulai harus berformat HH:mm.',
            'end_time.date_format' => 'Jam selesai harus berformat HH:mm.',
            'end_time.different' => 'Jam mulai dan selesai tidak boleh sama.',
        ])->validate();

        return DB::transaction(function () use ($doctor, $data, $scheduleId) {
            // Serialize all schedule edits and registrations for this doctor, including empty weeks.
            $doctor = Dokter::whereKey($doctor->id_dokter)->lockForUpdate()->firstOrFail();
            $schedule = $scheduleId === null
                ? new DoctorPracticeSchedule
                : $doctor->practiceSchedules()->whereKey($scheduleId)->firstOrFail();
            $schedule->fill($data);
            [$start, $end] = $this->weekRange($schedule);
            foreach ($doctor->practiceSchedules()->get() as $existing) {
                if ($existing->id === $scheduleId) {
                    continue;
                }
                [$otherStart, $otherEnd] = $this->weekRange($existing);
                foreach ([-10080, 0, 10080] as $offset) {
                    if ($start < $otherEnd + $offset && $otherStart + $offset < $end) {
                        throw ValidationException::withMessages([
                            'schedule' => 'Jadwal duplikat atau bertumpang tindih dengan interval lain, termasuk lintas tengah malam.',
                        ]);
                    }
                }
            }
            $this->assertSafeEffectiveEdit($doctor, $schedule);
            $doctor->practiceSchedules()->save($schedule);

            return $schedule;
        });
    }

    public function remove(Dokter $doctor, int $scheduleId): void
    {
        DB::transaction(function () use ($doctor, $scheduleId) {
            $doctor = Dokter::whereKey($doctor->id_dokter)->lockForUpdate()->firstOrFail();
            $schedule = $doctor->practiceSchedules()->whereKey($scheduleId)->firstOrFail();
            if ($schedule->visitRegistrations()->exists()) {
                throw ValidationException::withMessages([
                    'schedule' => 'Jadwal praktik sudah memiliki riwayat pendaftaran dan tidak dapat dihapus.',
                ]);
            }
            $schedule->delete();
        });
    }

    /** Effective dated occurrences, including adjacent dates for overnight overlap checks. */
    public function effectiveSessions(Dokter $doctor, CarbonInterface|string $date): array
    {
        $day = CarbonImmutable::parse($date, config('app.timezone'))->setTimezone(config('app.timezone'))->startOfDay();
        $dates = [$day->subDay()->toDateString(), $day->toDateString(), $day->addDay()->toDateString()];
        if ($doctor->relationLoaded('effectiveSessionRegistrations')
            && collect($dates)->diff($doctor->getRelation('effectiveSessionDates'))->isEmpty()) {
            $rows = $doctor->getRelation('effectiveSessionRegistrations')
                ->filter(fn ($row) => in_array($row->service_date->toDateString(), $dates, true));
        } else {
            $rows = $doctor->visitRegistrations()
                ->where(function ($query) use ($dates) {
                    foreach ($dates as $date) {
                        $query->orWhereDate('service_date', $date);
                    }
                })
                ->whereIn('queue_status', [...VisitRegistration::ACTIVE_QUEUE_STATUSES, VisitRegistration::QUEUE_COMPLETED])
                ->whereNotNull('session_start_at')->whereNotNull('session_end_at')
                ->orderBy('queue_number')->orderBy('id_registrasi')->get();
        }
        $snapshots = $rows->groupBy(fn ($row) => $row->doctor_practice_schedule_id.'|'.$row->service_date->toDateString());
        $sessions = [];
        foreach ([$day->subDay(), $day, $day->addDay()] as $occurrenceDate) {
            foreach ($doctor->practiceSchedules as $schedule) {
                $rows = $snapshots->get($schedule->id.'|'.$occurrenceDate->toDateString(), collect());
                if ($rows->isEmpty() && $schedule->weekday !== $occurrenceDate->dayOfWeekIso) {
                    continue;
                }
                $start = $rows->first()?->session_start_at ?? $occurrenceDate->setTimeFromTimeString($schedule->start_time);
                $end = $rows->first()?->session_end_at ?? $occurrenceDate->setTimeFromTimeString($schedule->end_time);
                if ($rows->isEmpty() && $end <= $start) {
                    $end = $end->addDay();
                }
                $sessions[] = [
                    'schedule_id' => $schedule->id,
                    'service_date' => $occurrenceDate->toDateString(),
                    'start' => $start, 'end' => $end,
                    'preserved' => $rows->isNotEmpty(),
                    'overlap_start' => $rows->min('session_start_at') ?? $start,
                    'overlap_end' => $rows->max('session_end_at') ?? $end,
                    'conflict' => $end <= $start || $rows->contains(fn ($row) => ! $row->session_start_at->equalTo($start) || ! $row->session_end_at->equalTo($end)),
                ];
            }
        }
        // Legacy registrations can outlive their schedule reference. They remain operable
        // within their own snapshots, but cannot admit new patients without a schedule.
        foreach ($snapshots->flatten(1)->whereNull('doctor_practice_schedule_id')
            ->unique(fn ($row) => $row->service_date->toDateString().'|'.$row->session_start_at.'|'.$row->session_end_at) as $row) {
            $sessions[] = [
                'schedule_id' => null,
                'service_date' => $row->service_date->toDateString(),
                'start' => $row->session_start_at, 'end' => $row->session_end_at,
                'preserved' => true,
                'overlap_start' => $row->session_start_at, 'overlap_end' => $row->session_end_at,
                'conflict' => $row->session_end_at <= $row->session_start_at,
            ];
        }
        foreach ($sessions as $i => $session) {
            foreach ($sessions as $j => $other) {
                if ($i < $j && $session['overlap_start'] < $other['overlap_end'] && $other['overlap_start'] < $session['overlap_end']) {
                    $sessions[$i]['conflict'] = $sessions[$j]['conflict'] = true;
                }
            }
        }
        foreach ($sessions as &$session) {
            unset($session['overlap_start'], $session['overlap_end']);
        }
        unset($session);
        usort($sessions, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $sessions;
    }

    /** Batch operational read models only; mutation endpoints resolve freshly locked records. */
    public function primeRegistrationSessions(iterable $registrations): void
    {
        $registrations = collect($registrations);
        if ($registrations->isEmpty()) {
            return;
        }
        $dates = $registrations->flatMap(function ($registration) {
            $day = CarbonImmutable::instance($registration->service_date);

            return [$day->subDay()->toDateString(), $day->toDateString(), $day->addDay()->toDateString()];
        })->unique()->values();
        $doctors = Dokter::with(['user', 'practiceSchedules'])
            ->whereIn('id_dokter', $registrations->pluck('id_dokter')->unique())->get()->keyBy('id_dokter');
        $snapshots = VisitRegistration::whereIn('id_dokter', $doctors->keys())
            ->where(function ($query) use ($dates) {
                foreach ($dates as $date) {
                    $query->orWhereDate('service_date', $date);
                }
            })
            ->whereIn('queue_status', [...VisitRegistration::ACTIVE_QUEUE_STATUSES, VisitRegistration::QUEUE_COMPLETED])
            ->whereNotNull('session_start_at')->whereNotNull('session_end_at')
            ->orderBy('queue_number')->orderBy('id_registrasi')->get()->groupBy('id_dokter');
        foreach ($doctors as $doctor) {
            $doctor->setRelation('effectiveSessionRegistrations', $snapshots->get($doctor->id_dokter, collect()));
            $doctor->setRelation('effectiveSessionDates', $dates);
        }
        foreach ($registrations as $registration) {
            $registration->setRelation('dokter', $doctors->get($registration->id_dokter));
        }
    }

    /** Intervals touching today's calendar date, using stored occurrence boundaries. */
    public function today(Dokter $doctor, ?CarbonInterface $at = null): array
    {
        $at = CarbonImmutable::instance($at ?? $this->now())->setTimezone(config('app.timezone'));
        $day = $at->startOfDay();
        $result = [];
        foreach ($this->effectiveSessions($doctor, $day) as $session) {
            if ($session['start'] >= $day->addDay() || $session['end'] <= $day) {
                continue;
            }
            $onDuty = $session['schedule_id'] !== null && ! $session['conflict'] && $this->isActive($doctor)
                && $at >= $session['start'] && $at < $session['end'];
            $session['label'] = $session['start']->format('d/m H:i').'–'.$session['end']->format('d/m H:i');
            $session['on_duty'] = $onDuty;
            $session['status'] = $session['conflict'] ? 'Konflik sesi tersimpan'
                : (! $this->isActive($doctor) ? 'Tidak Praktik'
                    : ($session['schedule_id'] === null ? 'Sesi tersimpan tanpa jadwal'
                        : ($onDuty ? 'Sedang Praktik' : ($at < $session['start'] ? 'Belum Praktik' : 'Selesai'))));
            $result[] = $session;
        }

        return $result;
    }

    public function currentInterval(Dokter $doctor, ?CarbonInterface $at = null): ?array
    {
        foreach ($this->today($doctor, $at) as $interval) {
            if ($interval['on_duty']) {
                return $interval;
            }
        }

        return null;
    }

    public function walkInInterval(Dokter $doctor, ?CarbonInterface $at = null): array
    {
        $at = CarbonImmutable::instance($at ?? $this->now())->setTimezone(config('app.timezone'));
        $sessions = $this->today($doctor, $at);
        foreach ($sessions as $session) {
            if ($session['on_duty']) {
                return $session;
            }
        }
        $message = 'Tidak ada sesi praktik yang memenuhi syarat saat ini atau akun dokter tidak aktif.';
        if ($this->isActive($doctor)) {
            if (collect($sessions)->contains(fn ($session) => $session['conflict'] && $session['end'] > $at)) {
                $message = self::CONFLICT_MESSAGE;
            } elseif (collect($sessions)->contains(fn ($session) => $at < $session['start'])) {
                $message = 'Sesi praktik belum mulai. Pilih reservasi atau tunggu hingga sesi dimulai.';
            } elseif ($sessions !== []) {
                $message = 'Sesi praktik sudah selesai.';
            }
        }
        throw ValidationException::withMessages(['id_dokter' => $message]);
    }

    /** Resolve only the intended schedule/date, never an unrelated doctor's occurrence. */
    public function sessionForSchedule(Dokter $doctor, int $scheduleId, CarbonInterface|string $date): array
    {
        $date = CarbonImmutable::parse($date, config('app.timezone'))->setTimezone(config('app.timezone'))->toDateString();
        $session = collect($this->effectiveSessions($doctor, $date))->first(fn ($session) => $session['schedule_id'] === $scheduleId && $session['service_date'] === $date);
        if (! $session || ! $this->isActive($doctor)) {
            throw ValidationException::withMessages(['service_date' => 'Tidak ada sesi praktik yang memenuhi syarat untuk dokter dan tanggal ini.']);
        }
        if ($session['conflict']) {
            throw ValidationException::withMessages(['doctor_practice_schedule_id' => self::CONFLICT_MESSAGE]);
        }

        return $session;
    }

    /** Reservations may precede the start, but must not select ended/conflicting sessions. */
    public function sessionsForDate(Dokter $doctor, CarbonInterface|string $date, ?CarbonInterface $at = null): array
    {
        $date = CarbonImmutable::parse($date, config('app.timezone'))->setTimezone(config('app.timezone'))->toDateString();
        $at ??= $this->now();
        if (! $this->isActive($doctor)) {
            return [];
        }

        return array_values(array_map(function ($session) {
            $session['label'] = $session['start']->format('H:i').'–'.$session['end']->format('H:i');

            return $session;
        }, array_filter($this->effectiveSessions($doctor, $date), fn ($session) => $session['service_date'] === $date && $session['schedule_id'] !== null && ! $session['conflict'] && $session['end'] > $at)));
    }

    public function registrationSessionError(VisitRegistration $registration, ?CarbonInterface $at = null): ?string
    {
        $at ??= $this->now();
        if ($registration->session_start_at === null || $registration->session_end_at === null
            || $registration->session_end_at <= $registration->session_start_at) {
            return self::CONFLICT_MESSAGE;
        }
        if ($at < $registration->session_start_at) {
            return 'Sesi praktik belum mulai.';
        }
        if ($at >= $registration->session_end_at) {
            return 'Sesi praktik sudah selesai.';
        }
        if (! $registration->dokter || ! $this->isActive($registration->dokter)) {
            return 'Tidak ada sesi praktik yang memenuhi syarat untuk pendaftaran ini.';
        }
        if ($registration->doctor_practice_schedule_id === null) {
            $session = collect($this->effectiveSessions($registration->dokter, $registration->service_date))
                ->first(fn ($session) => $session['schedule_id'] === null
                    && $session['service_date'] === $registration->service_date->toDateString()
                    && $registration->session_start_at?->equalTo($session['start'])
                    && $registration->session_end_at?->equalTo($session['end']));
            if (! $session || $session['conflict']) {
                return self::CONFLICT_MESSAGE;
            }
        } else {
            try {
                $session = $this->sessionForSchedule($registration->dokter, $registration->doctor_practice_schedule_id, $registration->service_date);
            } catch (ValidationException $exception) {
                return collect($exception->errors())->flatten()->first();
            }
        }
        if (! $registration->session_start_at?->equalTo($session['start'])
            || ! $registration->session_end_at?->equalTo($session['end'])) {
            return self::CONFLICT_MESSAGE;
        }

        return null;
    }

    /** Validate the proposed recurrence against preserved, still-open registrations. */
    private function assertSafeEffectiveEdit(Dokter $doctor, DoctorPracticeSchedule $proposed): void
    {
        $dates = $doctor->visitRegistrations()
            ->whereIn('queue_status', VisitRegistration::ACTIVE_QUEUE_STATUSES)
            ->where('session_end_at', '>', $this->now())
            ->pluck('service_date')->unique();
        $schedules = $doctor->practiceSchedules()->get()->reject(fn ($schedule) => $schedule->id === $proposed->id);
        $candidate = clone $doctor;
        // Unsaved new schedules need a distinct identity for effective overlap checking.
        $candidateSchedule = clone $proposed;
        $candidateSchedule->id ??= -1;
        $candidate->setRelation('practiceSchedules', $schedules->push($candidateSchedule));
        foreach ($dates as $date) {
            foreach ($this->effectiveSessions($candidate, $date) as $session) {
                if ($session['schedule_id'] === $candidateSchedule->id && $session['conflict']) {
                    throw ValidationException::withMessages([
                        'schedule' => self::CONFLICT_MESSAGE.' Tanggal terkait: '.CarbonImmutable::parse($date)->toDateString().'.',
                    ]);
                }
            }
        }
    }

    public function isActive(Dokter $doctor): bool
    {
        return $doctor->user?->status === 'active' && $doctor->user?->role === 'dokter';
    }

    public function intervalLabel(DoctorPracticeSchedule $schedule): string
    {
        $start = substr($schedule->start_time, 0, 5);
        $end = substr($schedule->end_time, 0, 5);

        return $start.'–'.$end.($end < $start ? ' (selesai hari berikutnya)' : '');
    }

    private function weekRange(DoctorPracticeSchedule $schedule): array
    {
        $minutes = fn ($time) => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        $start = ($schedule->weekday - 1) * 1440 + $minutes($schedule->start_time);
        $end = ($schedule->weekday - 1) * 1440 + $minutes($schedule->end_time);

        return [$start, $end <= $start ? $end + 1440 : $end];
    }
}
