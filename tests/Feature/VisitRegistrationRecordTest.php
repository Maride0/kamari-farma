<?php

namespace Tests\Feature;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VisitRegistrationRecordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:00:00', 'Asia/Jakarta'));
    }

    public function test_registration_has_stable_identity_and_session_snapshot(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 1, '09:00', '12:00');
        $registration = $this->createRegistration($this->patient('P1'), $doctor, $schedule);

        $this->assertStringStartsWith('REG', $registration->id_registrasi);
        $this->assertSame(1, $registration->queue_number);
        $this->assertSame(VisitRegistration::SOURCE_RESERVATION, $registration->source);
        $this->assertSame(VisitRegistration::ATTENDANCE_NOT_ARRIVED, $registration->attendance_status);
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->queue_status);
        $this->assertNull($registration->id_rme);
        $this->assertSame('2026-09-21', $registration->service_date->toDateString());
        $this->assertSame('09:00', $registration->session_start_at->format('H:i'));
        $this->assertSame('12:00', $registration->session_end_at->format('H:i'));

        $schedule->update(['start_time' => '10:00', 'end_time' => '13:00']);
        $this->assertSame('09:00', $registration->refresh()->session_start_at->format('H:i'));
    }

    public function test_queue_numbers_are_independent_per_doctor_and_session(): void
    {
        $doctorA = $this->doctor('D1');
        $doctorB = $this->doctor('D2');
        $morningA = $this->schedule($doctorA, 1, '09:00', '12:00');
        $afternoonA = $this->schedule($doctorA, 1, '13:00', '16:00');
        $morningB = $this->schedule($doctorB, 1, '09:00', '12:00');

        $this->assertSame(1, $this->createRegistration($this->patient('P1'), $doctorA, $morningA)->queue_number);
        $this->assertSame(2, $this->createRegistration($this->patient('P2'), $doctorA, $morningA)->queue_number);
        $this->assertSame(1, $this->createRegistration($this->patient('P3'), $doctorB, $morningB)->queue_number);
        $this->assertSame(1, $this->createRegistration($this->patient('P4'), $doctorA, $afternoonA)->queue_number);
    }

    public function test_same_patient_can_register_with_different_doctors_but_duplicate_active_session_is_rejected(): void
    {
        $patient = $this->patient('P1');
        $doctorA = $this->doctor('D1');
        $doctorB = $this->doctor('D2');
        $scheduleA = $this->schedule($doctorA);
        $scheduleB = $this->schedule($doctorB);
        $service = app(VisitRegistrationRecordService::class);

        $service->create($patient, $doctorA, $scheduleA, '2026-09-21');
        $service->create($patient, $doctorB, $scheduleB, '2026-09-21');

        $this->expectException(ValidationException::class);
        $service->create($patient, $doctorA, $scheduleA, '2026-09-21');
    }

    public function test_cancelled_registration_does_not_block_a_new_registration(): void
    {
        $patient = $this->patient('P1');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $service = app(VisitRegistrationRecordService::class);
        $first = $service->create($patient, $doctor, $schedule, '2026-09-21');
        $first->update(['queue_status' => VisitRegistration::QUEUE_CANCELLED, 'cancelled_at' => now()]);

        $replacement = $service->create($patient, $doctor, $schedule, '2026-09-21');
        $this->assertSame(2, $replacement->queue_number);
    }

    public function test_overnight_snapshot_ends_on_the_following_date(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 1, '22:00', '02:00');
        $registration = $this->createRegistration($this->patient('P1'), $doctor, $schedule);

        $this->assertSame('2026-09-21 22:00:00', $registration->session_start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-22 02:00:00', $registration->session_end_at->format('Y-m-d H:i:s'));
    }

    public function test_existing_rme_can_be_linked_only_when_identity_matches(): void
    {
        $patient = $this->patient('P1');
        $otherPatient = $this->patient('P2');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $registration = $this->createRegistration($patient, $doctor, $schedule);
        $rme = Rme::create([
            'id_rme' => 'RME-1', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => '2026-09-21', 'status_rme' => Rme::STATUS_DRAFT,
        ]);

        $linked = app(VisitRegistrationRecordService::class)->linkRme($registration, $rme);
        $this->assertSame($rme->id_rme, $linked->id_rme);
        $this->assertNull($this->createRegistration($otherPatient, $doctor, $schedule)->id_rme);
    }

    public function test_legacy_rme_without_registration_remains_valid_and_mismatched_link_is_rejected(): void
    {
        $patient = $this->patient('P1');
        $otherPatient = $this->patient('P2');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $registration = $this->createRegistration($patient, $doctor, $schedule);
        $legacy = Rme::create([
            'id_rme' => 'RME-LEGACY', 'id_pasien' => $otherPatient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => '2026-09-21', 'status_rme' => Rme::STATUS_FINAL,
        ]);

        $this->assertNull($legacy->refresh()->visitRegistration);
        $this->expectException(ValidationException::class);
        app(VisitRegistrationRecordService::class)->linkRme($registration, $legacy);
    }

    public function test_rme_link_requires_the_same_authoritative_service_date(): void
    {
        $patient = $this->patient('P1');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $registration = $this->createRegistration($patient, $doctor, $schedule);
        $rme = Rme::create([
            'id_rme' => 'RME-DATE-MISMATCH', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => '2026-09-22', 'registered_at' => '2026-09-22 09:00:00',
            'status_rme' => Rme::STATUS_DRAFT,
        ]);

        $this->expectException(ValidationException::class);
        app(VisitRegistrationRecordService::class)->linkRme($registration, $rme);
    }

    public function test_deleted_schedule_nulls_reference_but_preserves_session_snapshot_and_history(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $registration = $this->createRegistration($this->patient('P1'), $doctor, $schedule);
        $start = $registration->session_start_at->format('Y-m-d H:i:s');
        $end = $registration->session_end_at->format('Y-m-d H:i:s');
        $schedule->delete();

        $registration = $registration->refresh();
        $this->assertNull($registration->doctor_practice_schedule_id);
        $this->assertSame($start, $registration->session_start_at->format('Y-m-d H:i:s'));
        $this->assertSame($end, $registration->session_end_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, $registration->queue_number);
    }

    public function test_queue_scope_unique_index_is_a_final_guard_against_duplicate_numbers(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $registration = $this->createRegistration($this->patient('P1'), $doctor, $schedule);
        $attributes = $registration->getAttributes();
        $attributes['id_registrasi'] = 'REG-DUPLICATE';

        $this->expectException(QueryException::class);
        VisitRegistration::create($attributes);
    }

    private function createRegistration(Pasien $patient, Dokter $doctor, DoctorPracticeSchedule $schedule): VisitRegistration
    {
        return app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, '2026-09-21');
    }

    private function doctor(string $suffix): Dokter
    {
        $user = User::factory()->create(['role' => 'dokter', 'status' => 'active']);
        return Dokter::create(['id_dokter' => $suffix, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function schedule(Dokter $doctor, int $day = 1, string $start = '09:00', string $end = '12:00'): DoctorPracticeSchedule
    {
        return app(DoctorScheduleService::class)->save($doctor, compact('day', 'start', 'end') + ['weekday' => $day, 'start_time' => $start, 'end_time' => $end]);
    }
}
