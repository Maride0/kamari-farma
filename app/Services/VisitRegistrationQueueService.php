<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Rme;
use App\Models\VisitRegistration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VisitRegistrationQueueService
{
    public function __construct(private VisitRegistrationRecordService $records) {}

    public function checkIn(VisitRegistration $registration): VisitRegistration
    {
        return DB::transaction(function () use ($registration) {
            $locked = $this->lock($registration);
            $this->ensureReservation($locked);
            $this->ensureNotClosed($locked);
            $now = CarbonImmutable::now(config('app.timezone'));

            $locked->attendance_status = VisitRegistration::ATTENDANCE_ARRIVED;
            $locked->checked_in_at ??= $now;
            $locked->queue_positioned_at ??= $now;
            $locked->save();

            if (! $locked->id_rme) {
                $rme = new Rme([
                    'id_rme' => 'RME'.$now->format('YmdHis').Str::upper(Str::random(6)),
                    'id_pasien' => $locked->id_pasien,
                    'id_dokter' => $locked->id_dokter,
                    'tgl_kunjungan' => $now->toDateString(),
                    'status_rme' => Rme::STATUS_DRAFT,
                ]);
                $rme->registered_at = $now;
                $rme->save();
                $this->records->linkRme($locked, $rme);
            }

            return $locked->refresh();
        });
    }

    public function call(VisitRegistration $registration): VisitRegistration
    {
        return DB::transaction(function () use ($registration) {
            $locked = $this->lock($registration);
            $this->ensureOperational($locked);
            if ($locked->attendance_status !== VisitRegistration::ATTENDANCE_ARRIVED) {
                throw ValidationException::withMessages(['registration' => 'Pasien harus ditandai hadir sebelum dipanggil.']);
            }
            if ($locked->queue_status !== VisitRegistration::QUEUE_WAITING) {
                throw ValidationException::withMessages(['registration' => 'Pendaftaran ini tidak sedang menunggu untuk dipanggil.']);
            }
            $next = $this->nextWaiting($locked);
            if (! $next || $next->getKey() !== $locked->getKey()) {
                throw ValidationException::withMessages(['registration' => 'Panggilan harus mengikuti urutan antrean.']);
            }
            $locked->queue_status = VisitRegistration::QUEUE_CALLED;
            $locked->called_at ??= CarbonImmutable::now(config('app.timezone'));
            $locked->save();
            return $locked->refresh();
        });
    }

    public function skip(VisitRegistration $registration): VisitRegistration
    {
        return DB::transaction(function () use ($registration) {
            $locked = $this->lock($registration);
            $this->ensureOperational($locked);
            if ($locked->queue_status !== VisitRegistration::QUEUE_CALLED) {
                throw ValidationException::withMessages(['registration' => 'Pendaftaran hanya dapat dilewati setelah dipanggil.']);
            }
            $locked->queue_status = VisitRegistration::QUEUE_SKIPPED;
            $locked->skipped_at ??= CarbonImmutable::now(config('app.timezone'));
            $locked->save();
            return $locked->refresh();
        });
    }

    public function requeue(VisitRegistration $registration): VisitRegistration
    {
        return DB::transaction(function () use ($registration) {
            $locked = $this->lock($registration);
            $this->ensureOperational($locked);
            if ($locked->attendance_status !== VisitRegistration::ATTENDANCE_ARRIVED
                || $locked->queue_status !== VisitRegistration::QUEUE_SKIPPED) {
                throw ValidationException::withMessages(['registration' => 'Hanya pasien hadir yang telah dilewati yang dapat dimasukkan kembali ke antrean.']);
            }
            $locked->queue_status = VisitRegistration::QUEUE_WAITING;
            $locked->queue_positioned_at = CarbonImmutable::now(config('app.timezone'));
            $locked->save();
            return $locked->refresh();
        });
    }

    public function cancel(VisitRegistration $registration): VisitRegistration
    {
        return DB::transaction(function () use ($registration) {
            $locked = $this->lock($registration);

            if ($locked->queue_status !== VisitRegistration::QUEUE_WAITING) {
                throw ValidationException::withMessages([
                    'registration' => 'Kunjungan hanya dapat dibatalkan saat masih menunggu.',
                ]);
            }

            $locked->queue_status = VisitRegistration::QUEUE_CANCELLED;
            $locked->cancelled_at ??= CarbonImmutable::now(config('app.timezone'));
            $locked->save();

            return $locked->refresh();
        });
    }

    private function lock(VisitRegistration $registration): VisitRegistration
    {
        return VisitRegistration::whereKey($registration->getKey())->lockForUpdate()->firstOrFail();
    }

    private function ensureReservation(VisitRegistration $registration): void
    {
        if ($registration->source !== VisitRegistration::SOURCE_RESERVATION) {
            throw ValidationException::withMessages(['registration' => 'Check-in ini hanya berlaku untuk reservasi.']);
        }
    }

    private function ensureNotClosed(VisitRegistration $registration): void
    {
        if (in_array($registration->queue_status, [
            VisitRegistration::QUEUE_CANCELLED,
            VisitRegistration::QUEUE_COMPLETED,
            VisitRegistration::QUEUE_NO_SHOW,
        ], true)) {
            throw ValidationException::withMessages(['registration' => 'Pendaftaran sudah selesai atau tidak aktif.']);
        }
    }

    private function ensureOperational(VisitRegistration $registration): void
    {
        if (in_array($registration->queue_status, [
            VisitRegistration::QUEUE_CANCELLED,
            VisitRegistration::QUEUE_COMPLETED,
            VisitRegistration::QUEUE_NO_SHOW,
        ], true)) {
            throw ValidationException::withMessages(['registration' => 'Pendaftaran sudah selesai atau tidak aktif.']);
        }
    }

    private function nextWaiting(VisitRegistration $registration): ?VisitRegistration
    {
        $query = VisitRegistration::query()
            ->where('id_dokter', $registration->id_dokter)
            ->whereDate('service_date', $registration->service_date->toDateString())
            ->where('queue_status', VisitRegistration::QUEUE_WAITING)
            ->where(function ($query) use ($registration) {
                if ($registration->doctor_practice_schedule_id === null) {
                    $query->whereNull('doctor_practice_schedule_id');
                } else {
                    $query->where('doctor_practice_schedule_id', $registration->doctor_practice_schedule_id);
                }
            })
            ->orderByRaw('COALESCE(queue_positioned_at, reserved_at, checked_in_at, created_at) asc')
            ->orderBy('queue_number')
            ->orderBy('id_registrasi')
            ->lockForUpdate();

        return $query->first();
    }
}
