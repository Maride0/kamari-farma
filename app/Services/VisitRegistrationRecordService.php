<?php

namespace App\Services;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\VisitRegistration;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates the operational registration record used by the future reservation flow.
 * It intentionally does not create or modify an RME.
 */
class VisitRegistrationRecordService
{
    private ?VisitRegistrationCapacityService $capacity = null;

    public function __construct(?VisitRegistrationCapacityService $capacity = null)
    {
        $this->capacity = $capacity;
    }

    public function create(
        Pasien|string $pasien,
        Dokter|string $dokter,
        DoctorPracticeSchedule|int $schedule,
        CarbonInterface|string $serviceDate,
        string $source = VisitRegistration::SOURCE_RESERVATION,
        ?CarbonInterface $reservedAt = null,
    ): VisitRegistration {
        $patientId = $pasien instanceof Pasien ? $pasien->getKey() : $pasien;
        $doctorId = $dokter instanceof Dokter ? $dokter->getKey() : $dokter;
        $scheduleId = $schedule instanceof DoctorPracticeSchedule ? $schedule->getKey() : $schedule;
        $date = $this->date($serviceDate);

        if (! in_array($source, VisitRegistration::SOURCES, true)) {
            throw ValidationException::withMessages(['source' => 'Sumber pendaftaran tidak valid.']);
        }

        return DB::transaction(function () use ($patientId, $doctorId, $scheduleId, $date, $source, $reservedAt) {
            $patient = Pasien::whereKey($patientId)->firstOrFail();
            $doctor = Dokter::whereKey($doctorId)->lockForUpdate()->firstOrFail();
            $schedule = DoctorPracticeSchedule::whereKey($scheduleId)->lockForUpdate()->firstOrFail();

            if ($schedule->id_dokter !== $doctor->id_dokter) {
                throw ValidationException::withMessages(['doctor_practice_schedule_id' => 'Jadwal tidak sesuai dengan dokter.']);
            }
            if ((int) $schedule->weekday !== $date->dayOfWeekIso) {
                throw ValidationException::withMessages(['service_date' => 'Tanggal tidak sesuai dengan hari praktik.']);
            }

            $existing = VisitRegistration::query()
                ->where('id_pasien', $patient->getKey())
                ->where('id_dokter', $doctor->getKey())
                ->where('doctor_practice_schedule_id', $schedule->getKey())
                ->whereDate('service_date', $date->toDateString())
                ->whereIn('queue_status', VisitRegistration::ACTIVE_QUEUE_STATUSES)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'registration' => 'Pasien sudah memiliki pendaftaran aktif pada dokter dan sesi praktik ini.',
                ]);
            }

            [$start, $end] = $this->sessionBounds($date, $schedule->start_time, $schedule->end_time);
            [$start, $end] = ($this->capacity ??= app(VisitRegistrationCapacityService::class))
                ->occurrenceBounds($schedule->getKey(), $date, $start, $end);
            if ($source === VisitRegistration::SOURCE_RESERVATION
                && $end <= CarbonImmutable::now(config('app.timezone'))) {
                throw ValidationException::withMessages(['service_date' => 'Sesi praktik yang dipilih sudah selesai.']);
            }
            ($this->capacity ??= app(VisitRegistrationCapacityService::class))->assertAvailable($doctor, $schedule, $start, $end);
            $nextQueue = ((int) VisitRegistration::query()
                ->where('doctor_practice_schedule_id', $schedule->getKey())
                ->whereDate('service_date', $date->toDateString())
                ->max('queue_number')) + 1;

            $now = CarbonImmutable::now(config('app.timezone'));
            $registration = new VisitRegistration([
                'id_registrasi' => $this->generateId($now),
                'id_pasien' => $patient->getKey(),
                'id_dokter' => $doctor->getKey(),
                'doctor_practice_schedule_id' => $schedule->getKey(),
                'service_date' => $date->toDateString(),
                'session_start_at' => $start,
                'session_end_at' => $end,
                'queue_number' => $nextQueue,
                'source' => $source,
                'attendance_status' => VisitRegistration::ATTENDANCE_NOT_ARRIVED,
                'queue_status' => VisitRegistration::QUEUE_WAITING,
                'queue_positioned_at' => $reservedAt ?? $now,
                'reserved_at' => $reservedAt ?? $now,
            ]);
            $registration->save();

            return $registration->refresh();
        });
    }

    public function linkRme(VisitRegistration $registration, Rme $rme): VisitRegistration
    {
        return DB::transaction(function () use ($registration, $rme) {
            $lockedRegistration = VisitRegistration::whereKey($registration->getKey())->lockForUpdate()->firstOrFail();
            $lockedRme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedRegistration->id_pasien !== $lockedRme->id_pasien
                || $lockedRegistration->id_dokter !== $lockedRme->id_dokter) {
                throw ValidationException::withMessages([
                    'id_rme' => 'RME tidak sesuai dengan pasien dan dokter pendaftaran.',
                ]);
            }

            $registeredAt = $lockedRme->registered_at?->setTimezone(config('app.timezone'));
            $sessionStart = $lockedRegistration->session_start_at;
            $sessionEnd = $lockedRegistration->session_end_at;
            $dateMatches = $registeredAt
                ? ($registeredAt >= $sessionStart && $registeredAt < $sessionEnd)
                : in_array(
                    $lockedRme->tgl_kunjungan?->toDateString(),
                    array_values(array_unique([
                        $lockedRegistration->service_date->toDateString(),
                        $sessionEnd->toDateString(),
                    ])),
                    true
                );
            if (! $dateMatches) {
                throw ValidationException::withMessages([
                    'id_rme' => 'Waktu kunjungan RME tidak sesuai dengan sesi pendaftaran.',
                ]);
            }

            if ($lockedRegistration->id_rme !== null && $lockedRegistration->id_rme !== $lockedRme->getKey()) {
                throw ValidationException::withMessages(['id_rme' => 'Pendaftaran sudah terhubung ke RME lain.']);
            }

            if ($lockedRme->visitRegistration()->whereKeyNot($lockedRegistration->getKey())->exists()) {
                throw ValidationException::withMessages(['id_rme' => 'RME sudah terhubung ke pendaftaran lain.']);
            }

            $lockedRegistration->id_rme = $lockedRme->getKey();
            $lockedRegistration->save();

            return $lockedRegistration->refresh();
        });
    }

    public function markInService(VisitRegistration $registration, ?CarbonInterface $startedAt = null): VisitRegistration
    {
        return DB::transaction(function () use ($registration, $startedAt) {
            $locked = VisitRegistration::whereKey($registration->getKey())->lockForUpdate()->firstOrFail();
            if (in_array($locked->queue_status, [
                VisitRegistration::QUEUE_CANCELLED,
                VisitRegistration::QUEUE_COMPLETED,
                VisitRegistration::QUEUE_NO_SHOW,
            ], true)) {
                return $locked->refresh();
            }

            $locked->queue_status = VisitRegistration::QUEUE_IN_SERVICE;
            $locked->started_at ??= $startedAt ?? CarbonImmutable::now(config('app.timezone'));
            $locked->save();

            return $locked->refresh();
        });
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function sessionBounds(CarbonInterface|string $date, string $startTime, string $endTime): array
    {
        $day = $this->date($date);
        $start = $day->setTimeFromTimeString($startTime);
        $end = $day->setTimeFromTimeString($endTime);
        if ($end <= $start) {
            $end = $end->addDay();
        }

        return [$start, $end];
    }

    private function date(CarbonInterface|string $date): CarbonImmutable
    {
        return $date instanceof CarbonInterface
            ? CarbonImmutable::instance($date)->setTimezone(config('app.timezone'))->startOfDay()
            : CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
    }

    private function generateId(CarbonImmutable $now): string
    {
        return 'REG'.$now->format('YmdHis').Str::upper(Str::random(6));
    }
}
