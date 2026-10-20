<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Rme;
use App\Models\VisitRegistration;
use App\View\QueueNumber;
use Illuminate\Database\Eloquent\Builder;

/** Read-only operational selection for the dashboard; claim rules remain in RmeService. */
class DoctorDashboardQueueService
{
    public function __construct(private VisitRegistrationQueueService $queue) {}

    public function forDoctor(Dokter $doctor): array
    {
        $base = VisitRegistration::where('id_dokter', $doctor->id_dokter)
            ->where('attendance_status', VisitRegistration::ATTENDANCE_ARRIVED)
            ->whereIn('queue_status', [VisitRegistration::QUEUE_WAITING, VisitRegistration::QUEUE_CALLED, VisitRegistration::QUEUE_IN_SERVICE])
            ->whereHas('rme', fn ($rme) => $rme->where('id_dokter', $doctor->id_dokter)
                ->whereIn('status_rme', [Rme::STATUS_DRAFT, Rme::STATUS_CLAIMED]));
        $currentExamination = Rme::with(['pasien', 'visitRegistration'])
            ->where('id_dokter', $doctor->id_dokter)->where('status_rme', Rme::STATUS_CLAIMED)
            ->orderBy('id_rme')->first();
        $busyRegistration = VisitRegistration::with(['pasien', 'rme'])
            ->where('id_dokter', $doctor->id_dokter)->where('queue_status', VisitRegistration::QUEUE_IN_SERVICE)
            ->orderBy('id_registrasi')->first();
        $doctorExamining = $currentExamination !== null || $busyRegistration !== null;
        $nextPatient = null;
        if (! $doctorExamining) {
            $nextPatient = $this->ordered((clone $base)->where('queue_status', VisitRegistration::QUEUE_CALLED))
                ->with(['pasien', 'rme'])->first();
            if (! $nextPatient) {
                // Resolve heads from the entire session, before applying any dashboard row limit.
                $candidateIds = (clone $base)->where('queue_status', VisitRegistration::QUEUE_WAITING)
                    ->selectRaw('MIN(id_registrasi) AS candidate_id')
                    ->groupBy('id_dokter', 'doctor_practice_schedule_id', 'service_date')->pluck('candidate_id');
                $candidates = VisitRegistration::whereIn('id_registrasi', $candidateIds)->get();
                $headIds = $this->queue->callableRegistrationIds($candidates);
                $nextPatient = $this->ordered((clone $base)->whereIn('id_registrasi', $headIds))
                    ->with(['pasien', 'rme'])->first();
            }
        }
        $queueItems = $this->ordered((clone $base)->orderByRaw("CASE WHEN queue_status = 'called' THEN 0 WHEN queue_status = 'in_service' THEN 1 ELSE 2 END"))->with(['pasien', 'rme'])
            ->limit(8)->get();
        $currentRegistration = $currentExamination?->visitRegistration ?? $busyRegistration;
        $codes = $queueItems->concat(collect([$nextPatient, $currentRegistration])->filter());

        return compact('queueItems', 'nextPatient', 'currentExamination', 'currentRegistration', 'doctorExamining')
            + ['queueCodes' => QueueNumber::forRegistrations($codes)];
    }

    private function ordered(Builder $query): Builder
    {
        return $query->orderBy('service_date')->orderBy('session_start_at')
            ->orderByRaw('COALESCE(queue_positioned_at, reserved_at, checked_in_at, created_at) asc')
            ->orderBy('queue_number')->orderBy('id_registrasi');
    }

    public static function status(VisitRegistration $registration): string
    {
        return match ($registration->queue_status) {
            VisitRegistration::QUEUE_CALLED => 'Dipanggil',
            VisitRegistration::QUEUE_IN_SERVICE => 'Sedang Diperiksa',
            default => 'Menunggu',
        };
    }
}
