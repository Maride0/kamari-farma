<?php

namespace Tests\Feature;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\RmeService;
use App\Services\VisitRegistrationRecordService;
use App\Services\VisitRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class WalkInVisitRegistrationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:00:00', 'Asia/Jakarta'));
    }

    public function test_cashier_walk_in_creates_arrived_registration_and_linked_draft_rme(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $patient = $this->patient('P1');

        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
        ])->assertRedirect(route('kasir.pendaftaran.index'))->assertSessionHasNoErrors();

        $rme = Rme::firstOrFail();
        $registration = VisitRegistration::firstOrFail();
        $this->assertSame(VisitRegistration::SOURCE_WALK_IN, $registration->source);
        $this->assertSame(VisitRegistration::ATTENDANCE_ARRIVED, $registration->attendance_status);
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->queue_status);
        $this->assertSame($schedule->id, $registration->doctor_practice_schedule_id);
        $this->assertSame(1, $registration->queue_number);
        $this->assertSame($rme->id_rme, $registration->id_rme);
        $this->assertSame(Rme::STATUS_DRAFT, $rme->status_rme);
        $this->assertSame($patient->id_pasien, $rme->id_pasien);
        $this->assertSame($doctor->id_dokter, $rme->id_dokter);
        $this->assertSame('2026-09-21', $rme->registered_at->toDateString());
        $this->assertNotNull($registration->checked_in_at);
    }

    public function test_duplicate_walk_in_is_rejected_but_same_patient_can_use_another_doctor(): void
    {
        $cashier = $this->user('kasir');
        $doctorA = $this->doctor('D1');
        $doctorB = $this->doctor('D2');
        $this->schedule($doctorA);
        $this->schedule($doctorB);
        $patient = $this->patient('P1');
        $payload = ['id_pasien' => $patient->id_pasien, 'id_dokter' => $doctorA->id_dokter];

        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), $payload)->assertSessionHasErrors('registration');
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctorB->id_dokter,
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, VisitRegistration::count());
        $this->assertSame(2, Rme::count());
    }

    public function test_walk_in_uses_the_exact_active_interval_and_overnight_session_occurrence(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $this->schedule($doctor, 1, '09:00', '12:00');
        $later = $this->schedule($doctor, 1, '13:00', '16:00');
        $patient = $this->patient('P1');

        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
        ])->assertSessionHasNoErrors();
        $registration = VisitRegistration::firstOrFail();
        $this->assertNotSame($later->id, $registration->doctor_practice_schedule_id);
        $this->assertSame('09:00', $registration->session_start_at->format('H:i'));

        $this->travelTo(CarbonImmutable::parse('2026-09-22 01:00:00', 'Asia/Jakarta'));
        $overnightDoctor = $this->doctor('D2');
        $overnight = $this->schedule($overnightDoctor, 1, '22:00', '02:00');
        $overnightPatient = $this->patient('P2');
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $overnightPatient->id_pasien, 'id_dokter' => $overnightDoctor->id_dokter,
        ])->assertSessionHasNoErrors();

        $overnightRegistration = VisitRegistration::where('doctor_practice_schedule_id', $overnight->id)->firstOrFail();
        $overnightRme = $overnightRegistration->rme;
        $this->assertSame('2026-09-21', $overnightRegistration->service_date->toDateString());
        $this->assertSame('2026-09-22', $overnightRme->registered_at->toDateString());
        $this->assertSame('2026-09-21 22:00:00', $overnightRegistration->session_start_at->format('Y-m-d H:i:s'));
    }

    public function test_current_doctor_queue_reads_walk_in_rme_but_walk_in_cancellation_is_rejected(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $this->schedule($doctor);
        $patient = $this->patient('P1');
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
        ])->assertSessionHasNoErrors();

        $rme = Rme::firstOrFail();
        $this->actingAs($doctor->user)->get(route('dokter.ui.antrian.index'))->assertOk()->assertSee($rme->id_rme);
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.cancel', $rme))->assertSessionHasErrors();
        $this->assertSame(VisitRegistration::QUEUE_WAITING, VisitRegistration::firstOrFail()->refresh()->queue_status);
        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    public function test_claim_and_finalize_synchronize_linked_registration_and_completed_visit_can_register_again(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $this->schedule($doctor);
        $patient = $this->patient('P1');
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
        ])->assertSessionHasNoErrors();

        $registration = VisitRegistration::firstOrFail();
        $rme = $registration->rme;
        $service = app(RmeService::class);
        app(\App\Services\VisitRegistrationQueueService::class)->call($registration);
        $service->claim($rme, $doctor);
        $startedAt = $registration->refresh()->started_at;
        $this->assertSame(VisitRegistration::QUEUE_IN_SERVICE, $registration->queue_status);
        $this->assertNotNull($startedAt);
        $service->claim($rme->refresh(), $doctor);
        $this->assertTrue($startedAt->equalTo($registration->refresh()->started_at));

        $rme->keluhan = 'Keluhan';
        $rme->diagnosis = 'Diagnosis';
        $rme->save();
        $service->finalize($rme->refresh(), $doctor);
        $this->assertSame(VisitRegistration::QUEUE_COMPLETED, $registration->refresh()->queue_status);
        $this->assertNotNull($registration->completed_at);

        $replacement = app(VisitRegistrationService::class)->register($cashier, $patient->id_pasien, $doctor->id_dokter);
        $this->assertSame(2, VisitRegistration::where('id_dokter', $doctor->id_dokter)->max('queue_number'));
        $this->assertNotSame($rme->id_rme, $replacement->id_rme);
    }

    public function test_doctor_originated_registration_waits_for_explicit_examination_and_finalizes_to_completed(): void
    {
        $doctor = $this->doctor('D1');
        $this->schedule($doctor);
        $patient = $this->patient('P1');
        $rme = app(VisitRegistrationService::class)->register(
            $doctor->user,
            $patient->id_pasien,
            $doctor->id_dokter,
        );

        $registration = VisitRegistration::firstOrFail();
        $this->assertSame(Rme::STATUS_DRAFT, $rme->status_rme);
        $this->assertSame(VisitRegistration::ATTENDANCE_ARRIVED, $registration->attendance_status);
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->queue_status);
        $this->assertNull($registration->started_at);
        app(\App\Services\VisitRegistrationQueueService::class)->call($registration);
        $this->actingAs($doctor->user)->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasNoErrors();
        $rme->refresh();
        $this->assertNotNull($registration->refresh()->started_at);

        $rme->keluhan = 'Keluhan';
        $rme->diagnosis = 'Diagnosis';
        $rme->save();
        app(RmeService::class)->finalize($rme->refresh(), $doctor);

        $this->assertSame(VisitRegistration::QUEUE_COMPLETED, $registration->refresh()->queue_status);
        $this->assertNotNull($registration->completed_at);
    }

    public function test_legacy_draft_without_registration_cannot_start_a_new_examination(): void
    {
        $doctor = $this->doctor('D1');
        $patient = $this->patient('P1');
        $rme = Rme::create([
            'id_rme' => 'RME-LEGACY-A2', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => '2026-09-21', 'registered_at' => '2026-09-21 09:00:00',
            'status_rme' => Rme::STATUS_DRAFT,
        ]);
        try {
            app(RmeService::class)->claim($rme, $doctor);
            $this->fail('Legacy draft without a called registration must not start a new examination.');
        } catch (\RuntimeException) {
            $this->assertSame(Rme::STATUS_DRAFT, $rme->refresh()->status_rme);
        }
        $this->assertNull($rme->visitRegistration);
    }

    public function test_rme_check_in_outside_the_session_interval_cannot_be_linked(): void
    {
        $patient = $this->patient('P1');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor);
        $registration = app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, '2026-09-21');
        $rme = new Rme([
            'id_rme' => 'RME-OUTSIDE-A2', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => '2026-09-21',
            'status_rme' => Rme::STATUS_DRAFT,
        ]);
        $rme->registered_at = '2026-09-21 13:00:00';
        $rme->save();

        $this->expectException(ValidationException::class);
        app(VisitRegistrationRecordService::class)->linkRme($registration, $rme);
    }

    public function test_orchestration_rolls_back_registration_when_rme_linking_fails(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $this->schedule($doctor);
        $patient = $this->patient('P1');
        $mock = Mockery::mock(VisitRegistrationRecordService::class)->makePartial();
        $mock->shouldReceive('create')->passthru();
        $mock->shouldReceive('linkRme')->andThrow(new RuntimeException('forced link failure'));
        $this->app->instance(VisitRegistrationRecordService::class, $mock);

        $this->expectException(RuntimeException::class);
        try {
            app(VisitRegistrationService::class)->register($cashier, $patient->id_pasien, $doctor->id_dokter);
        } finally {
            $this->assertSame(0, VisitRegistration::count());
            $this->assertSame(0, Rme::count());
        }
    }

    private function doctor(string $id): Dokter
    {
        $user = $this->user('dokter');

        return Dokter::create(['id_dokter' => $id, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function schedule(Dokter $doctor, int $weekday = 1, string $start = '09:00', string $end = '12:00'): DoctorPracticeSchedule
    {
        return app(DoctorScheduleService::class)->save($doctor, [
            'weekday' => $weekday, 'start_time' => $start, 'end_time' => $end,
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active']);
    }
}
