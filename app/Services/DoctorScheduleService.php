<?php

namespace App\Services;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DoctorScheduleService
{
    public const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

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

    /** Intervals touching today's calendar date, including the previous night's carryover. */
    public function today(Dokter $doctor, ?CarbonInterface $at = null): array
    {
        $at = CarbonImmutable::instance($at ?? $this->now())->setTimezone(config('app.timezone'));
        $day = $at->startOfDay();
        $result = [];
        foreach ($doctor->practiceSchedules as $schedule) {
            foreach ([$day->subDay(), $day] as $date) {
                if ($schedule->weekday !== $date->dayOfWeekIso) {
                    continue;
                }
                $start = $date->setTimeFromTimeString($schedule->start_time);
                $end = $date->setTimeFromTimeString($schedule->end_time);
                if ($end <= $start) {
                    $end = $end->addDay();
                }
                if ($end <= $day) {
                    continue;
                }
                $onDuty = $at >= $start && $at < $end && $this->isActive($doctor);
                $result[] = [
                    'schedule_id' => $schedule->id,
                    'start' => $start, 'end' => $end,
                    'label' => $start->format('d/m H:i').'–'.$end->format('d/m H:i'),
                    'status' => ! $this->isActive($doctor) ? 'Tidak Praktik'
                        : ($onDuty ? 'Sedang Praktik' : ($at < $start ? 'Belum Praktik' : 'Selesai')),
                    'on_duty' => $onDuty,
                ];
            }
        }
        usort($result, fn ($a, $b) => $a['start'] <=> $b['start']);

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

    /** Recurring practice intervals for a selected dated occurrence. */
    public function sessionsForDate(Dokter $doctor, CarbonInterface|string $date, ?CarbonInterface $at = null): array
    {
        $day = $date instanceof CarbonInterface
            ? CarbonImmutable::instance($date)->setTimezone(config('app.timezone'))->startOfDay()
            : CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
        $now = CarbonImmutable::instance($at ?? $this->now())->setTimezone(config('app.timezone'));
        $sessions = [];

        if (! $this->isActive($doctor)) {
            return [];
        }

        foreach ($doctor->practiceSchedules as $schedule) {
            if ((int) $schedule->weekday !== $day->dayOfWeekIso) {
                continue;
            }
            $start = $day->setTimeFromTimeString($schedule->start_time);
            $end = $day->setTimeFromTimeString($schedule->end_time);
            if ($end <= $start) {
                $end = $end->addDay();
            }
            if ($end <= $now) {
                continue;
            }
            $sessions[] = [
                'schedule_id' => $schedule->id,
                'start' => $start,
                'end' => $end,
                'label' => $start->format('H:i').'–'.$end->format('H:i'),
            ];
        }

        usort($sessions, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $sessions;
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
