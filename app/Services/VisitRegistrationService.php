<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VisitRegistrationService
{
    public function __construct(
        private DoctorScheduleService $schedules,
        private VisitRegistrationRecordService $records,
        private VisitRegistrationCapacityService $capacity,
    ) {}

    public function register(User $actor, string $patientId, string $doctorId, ?string $complaint = null): Rme
    {
        return DB::transaction(function () use ($actor, $patientId, $doctorId, $complaint) {
            abort_unless($actor->status === 'active' && in_array($actor->role, ['kasir', 'dokter'], true), 403);
            $doctor = Dokter::whereKey($doctorId)->lockForUpdate()->firstOrFail();
            $doctor->setRelation('user', User::whereKey($doctor->user_id)->lockForUpdate()->firstOrFail());
            if ($actor->role === 'dokter' && $doctor->user_id !== $actor->id) {
                throw ValidationException::withMessages(['id_dokter' => 'Dokter kunjungan harus sesuai dengan dokter yang sedang masuk.']);
            }
            Pasien::whereKey($patientId)->firstOrFail();
            $at = $this->schedules->now();
            $interval = $this->preservedOrCurrentInterval($doctor, $at);
            if (! $interval) {
                throw ValidationException::withMessages(['id_dokter' => 'Dokter tidak sedang praktik atau akun tidak aktif. Muat ulang jadwal dan pilih dokter yang sedang praktik.']);
            }
            $schedule = $doctor->practiceSchedules()->whereKey($interval['schedule_id'])->firstOrFail();
            $registration = $this->records->create(
                $patientId,
                $doctor->id_dokter,
                $schedule,
                $interval['start']->toDateString(),
                VisitRegistration::SOURCE_WALK_IN,
                $at,
            );
            $registration->attendance_status = VisitRegistration::ATTENDANCE_ARRIVED;
            $registration->checked_in_at = $at;
            $registration->queue_status = VisitRegistration::QUEUE_WAITING;
            $registration->save();

            $rme = new Rme([
                'id_rme' => 'RME'.$at->format('YmdHis').Str::upper(Str::random(6)),
                'id_pasien' => $patientId,
                'id_dokter' => $doctor->id_dokter,
                'tgl_kunjungan' => $at->toDateString(),
                'keluhan' => $complaint,
                'status_rme' => $actor->role === 'dokter' ? Rme::STATUS_CLAIMED : Rme::STATUS_DRAFT,
            ]);
            $rme->registered_at = $at;
            $rme->save();
            $this->records->linkRme($registration, $rme);
            if ($rme->status_rme === Rme::STATUS_CLAIMED) {
                $this->records->markInService($registration, $at);
            }

            return $rme;
        });
    }

    private function preservedOrCurrentInterval(Dokter $doctor, $at): ?array
    {
        $preserved = $this->capacity->activeOccurrenceFor($doctor, $at);
        if ($preserved) {
            $schedule = $doctor->practiceSchedules()->whereKey($preserved->doctor_practice_schedule_id)->first();
            if (! $schedule) {
                throw ValidationException::withMessages(['id_dokter' => 'Sesi praktik tersimpan tidak lagi tersedia untuk pendaftaran walk-in.']);
            }

            return [
                'schedule_id' => $schedule->getKey(),
                'start' => $preserved->session_start_at,
                'end' => $preserved->session_end_at,
            ];
        }

        $interval = $this->schedules->currentInterval($doctor, $at);
        if (! $interval) {
            return null;
        }

        $existing = $this->capacity->occurrenceForScheduleDate($doctor, $interval['schedule_id'], $interval['start']);
        if ($existing) {
            if ($at < $existing->session_start_at || $at >= $existing->session_end_at) {
                throw ValidationException::withMessages(['id_dokter' => 'Sesi praktik tersimpan untuk hari ini sudah selesai.']);
            }

            $interval['start'] = $existing->session_start_at;
            $interval['end'] = $existing->session_end_at;
        }

        return $interval;
    }
}
