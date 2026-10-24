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
use App\Services\VisitRegistrationQueueService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class VisitRegistrationQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:00:00', 'Asia/Jakarta'));
    }

    public function test_reservation_check_in_creates_one_draft_rme_and_is_idempotent(): void
    {
        $cashier = $this->user('kasir');
        [$registration, $doctor] = $this->reservation();
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.registration.check-in', $registration))->assertRedirect();
        $registration->refresh();
        $rme = $registration->rme()->firstOrFail();
        $this->assertSame(VisitRegistration::ATTENDANCE_ARRIVED, $registration->attendance_status);
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->queue_status);
        $this->assertSame(Rme::STATUS_DRAFT, $rme->status_rme);
        $this->assertSame(1, Rme::count());
        $originalRme = $rme->id_rme;
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.registration.check-in', $registration))->assertRedirect();
        $this->assertSame(1, Rme::count());
        $this->assertSame($originalRme, $registration->refresh()->id_rme);
        $this->assertSame($doctor->id_dokter, $rme->id_dokter);
    }

    public function test_call_skip_late_arrival_and_requeue_preserve_registration_and_queue_number(): void
    {
        $cashier = $this->user('kasir');
        [$registration] = $this->reservation();
        $originalNumber = $registration->queue_number;
        app(VisitRegistrationQueueService::class)->checkIn($registration);
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.registration.call', $registration))->assertRedirect();
        $this->assertSame(VisitRegistration::QUEUE_CALLED, $registration->refresh()->queue_status);
        $this->assertNotNull($registration->called_at);

        // Keep the existing late-arrival skip/requeue coverage without allowing
        // the normal call path to bypass the attendance guard.
        $registration->forceFill([
            'attendance_status' => VisitRegistration::ATTENDANCE_NOT_ARRIVED,
            'queue_status' => VisitRegistration::QUEUE_CALLED,
        ])->save();
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.registration.skip', $registration))->assertRedirect();
        $this->assertSame(VisitRegistration::QUEUE_SKIPPED, $registration->refresh()->queue_status);
        $this->assertNotNull($registration->skipped_at);
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.registration.check-in', $registration))->assertRedirect();
        $this->assertSame(VisitRegistration::ATTENDANCE_ARRIVED, $registration->refresh()->attendance_status);
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.registration.requeue', $registration))->assertRedirect();
        $registration->refresh();
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->queue_status);
        $this->assertSame($originalNumber, $registration->queue_number);
        $this->assertNotNull($registration->queue_positioned_at);
    }

    public function test_call_only_allows_the_first_waiting_registration_in_a_session(): void
    {
        $doctor = $this->doctor('HEAD');
        $schedule = $this->schedule($doctor);
        $records = app(\App\Services\VisitRegistrationRecordService::class);
        $first = $records->create($this->patient('HEAD1'), $doctor, $schedule, '2026-09-21');
        $second = $records->create($this->patient('HEAD2'), $doctor, $schedule, '2026-09-21');
        app(VisitRegistrationQueueService::class)->checkIn($first);
        app(VisitRegistrationQueueService::class)->checkIn($second);

        try {
            app(VisitRegistrationQueueService::class)->call($second);
            $this->fail('A later queue entry must not be callable before the queue head.');
        } catch (ValidationException) {
            // Expected queue-head protection.
        }
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $second->refresh()->queue_status);

        app(VisitRegistrationQueueService::class)->call($first);
        $this->assertSame(VisitRegistration::QUEUE_CALLED, $first->refresh()->queue_status);
    }

    public function test_absent_reservation_cannot_be_called_before_check_in(): void
    {
        [$registration] = $this->reservation('ABSENT-CALL');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Pasien harus ditandai hadir sebelum dipanggil.');

        app(VisitRegistrationQueueService::class)->call($registration);
    }

    public function test_cancellation_preserves_registration_identity_and_queue_number(): void
    {
        $cashier = $this->user('kasir');
        [$registration] = $this->reservation('CANCEL');
        $identity = [
            'id_registrasi' => $registration->id_registrasi,
            'id_pasien' => $registration->id_pasien,
            'id_dokter' => $registration->id_dokter,
            'queue_number' => $registration->queue_number,
            'service_date' => $registration->service_date->toDateString(),
        ];

        $this->actingAs($cashier)
            ->post(route('kasir.pendaftaran.registration.cancel', $registration))
            ->assertRedirect(route('kasir.pendaftaran.index'))
            ->assertSessionHasNoErrors();

        $registration->refresh();
        $this->assertSame(VisitRegistration::QUEUE_CANCELLED, $registration->queue_status);
        $this->assertNotNull($registration->cancelled_at);
        $this->assertSame($identity['id_registrasi'], $registration->id_registrasi);
        $this->assertSame($identity['id_pasien'], $registration->id_pasien);
        $this->assertSame($identity['id_dokter'], $registration->id_dokter);
        $this->assertSame($identity['queue_number'], $registration->queue_number);
        $this->assertSame($identity['service_date'], $registration->service_date->toDateString());
        $this->assertDatabaseHas('visit_registrations', ['id_registrasi' => $registration->id_registrasi]);
    }

    public function test_cancellation_rejects_called_completed_and_cancelled_registrations(): void
    {
        $service = app(VisitRegistrationQueueService::class);

        foreach ([VisitRegistration::QUEUE_CALLED, VisitRegistration::QUEUE_COMPLETED, VisitRegistration::QUEUE_CANCELLED] as $index => $status) {
            [$registration] = $this->reservation('C'.$index);
            $registration->update(['queue_status' => $status]);

            try {
                $service->cancel($registration);
                $this->fail('A non-waiting registration must not be cancelled.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('registration', $e->errors());
            }

            $this->assertSame($status, $registration->refresh()->queue_status);
        }
    }

    public function test_cancelling_checked_in_draft_is_rejected_and_keeps_rme_and_registration(): void
    {
        $cashier = $this->user('kasir');
        [$registration] = $this->reservation('RME-CANCEL');
        app(VisitRegistrationQueueService::class)->checkIn($registration);
        $rme = $registration->refresh()->rme;
        $id = $registration->id_registrasi;
        $rmeId = $rme->id_rme;

        $this->actingAs($cashier)
            ->post(route('kasir.pendaftaran.registration.cancel', $registration))
            ->assertRedirect()
            ->assertSessionHasErrors('registration');

        $this->assertDatabaseHas('visit_registrations', [
            'id_registrasi' => $id,
            'queue_status' => VisitRegistration::QUEUE_WAITING,
        ]);
        $this->assertDatabaseHas('rmes', ['id_rme' => $rmeId]);
        $this->assertSame(1, VisitRegistration::whereKey($id)->count());
    }

    public function test_cashier_cannot_bypass_rme_lifecycle_through_registration_cancel_route(): void
    {
        $cashier = $this->user('kasir');
        [$registration, $doctor] = $this->reservation('CLAIMED-CANCEL');
        app(VisitRegistrationQueueService::class)->checkIn($registration);
        $rme = $registration->refresh()->rme;
        app(VisitRegistrationQueueService::class)->call($registration);
        app(RmeService::class)->claim($rme, $doctor);
        $registration->refresh()->forceFill(['queue_status' => VisitRegistration::QUEUE_WAITING])->save();

        $this->actingAs($cashier)
            ->post(route('kasir.pendaftaran.registration.cancel', $registration))
            ->assertRedirect()
            ->assertSessionHasErrors('registration');

        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->refresh()->queue_status);
        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme, 'status_rme' => Rme::STATUS_CLAIMED]);
    }

    public function test_called_arrived_patient_can_be_skipped_and_requeued(): void
    {
        [$registration] = $this->reservation('ARRIVED');
        $queue = app(VisitRegistrationQueueService::class);
        $queue->checkIn($registration);
        $queue->call($registration);

        $queue->skip($registration);
        $this->assertSame(VisitRegistration::QUEUE_SKIPPED, $registration->refresh()->queue_status);
        $this->assertSame(VisitRegistration::ATTENDANCE_ARRIVED, $registration->attendance_status);
        $queue->requeue($registration);
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->refresh()->queue_status);
    }

    public function test_skip_accepts_only_called_state(): void
    {
        $service = app(VisitRegistrationQueueService::class);

        foreach ([
            VisitRegistration::QUEUE_WAITING,
            VisitRegistration::QUEUE_IN_SERVICE,
            VisitRegistration::QUEUE_COMPLETED,
            VisitRegistration::QUEUE_CANCELLED,
            VisitRegistration::QUEUE_NO_SHOW,
        ] as $index => $status) {
            [$registration] = $this->reservation('SKIP'.$index);
            $registration->update(['queue_status' => $status]);

            try {
                $service->skip($registration);
                $this->fail('Only called registrations may be skipped.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('registration', $e->errors());
            }

            $this->assertSame($status, $registration->refresh()->queue_status);
        }
    }

    public function test_requeue_moves_registration_after_current_waiting_queue(): void
    {
        $service = app(VisitRegistrationQueueService::class);
        [$first] = $this->reservation('P1');
        [$second] = $this->reservation('P2');
        $service->checkIn($first);
        $service->call($first);
        $first->refresh()->forceFill(['attendance_status' => VisitRegistration::ATTENDANCE_NOT_ARRIVED])->save();
        $service->skip($first);
        $service->checkIn($first);
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:01:00', 'Asia/Jakarta'));
        $service->requeue($first);
        $ordered = VisitRegistration::whereIn('id_registrasi', [$first->id_registrasi, $second->id_registrasi])
            ->where('queue_status', VisitRegistration::QUEUE_WAITING)
            ->orderBy('queue_positioned_at')->pluck('id_registrasi')->all();
        $this->assertSame([$second->id_registrasi, $first->id_registrasi], $ordered);
    }

    public function test_doctor_queue_excludes_not_arrived_reservations_and_is_scoped_to_doctor(): void
    {
        $doctor = $this->doctor('D1');
        $otherDoctor = $this->doctor('D2');
        $schedule = $this->schedule($doctor);
        $otherSchedule = $this->schedule($otherDoctor);
        $notArrived = app(\App\Services\VisitRegistrationRecordService::class)->create($this->patient('P1'), $doctor, $schedule, '2026-09-21');
        $other = app(\App\Services\VisitRegistrationRecordService::class)->create($this->patient('P2'), $otherDoctor, $otherSchedule, '2026-09-21');
        $this->actingAs($doctor->user)->get(route('dokter.ui.antrian.index'))->assertOk()->assertDontSee($notArrived->id_registrasi)->assertDontSee($other->id_registrasi);
        app(VisitRegistrationQueueService::class)->checkIn($notArrived);
        $rme = $notArrived->refresh()->rme;
        $this->actingAs($doctor->user)->get(route('dokter.ui.antrian.index'))->assertSee($rme->id_rme);
        $this->actingAs($otherDoctor->user)->get(route('dokter.ui.antrian.index'))->assertDontSee($rme->id_rme);
    }

    public function test_cashier_operational_list_includes_walk_in_and_reservation_records(): void
    {
        $cashier = $this->user('kasir');
        [$walkIn] = $this->reservation('W1');
        $walkIn->update([
            'source' => VisitRegistration::SOURCE_WALK_IN,
            'attendance_status' => VisitRegistration::ATTENDANCE_ARRIVED,
        ]);
        [$reservation] = $this->reservation('R2');

        $this->actingAs($cashier)
            ->get(route('kasir.antrean.index'))
            ->assertOk()
            ->assertSee($walkIn->id_registrasi)
            ->assertSee($reservation->id_registrasi);
    }

    public function test_claim_and_finalize_update_registration_lifecycle(): void
    {
        [$registration, $doctor] = $this->reservation();
        app(VisitRegistrationQueueService::class)->checkIn($registration);
        $rme = $registration->refresh()->rme;
        app(VisitRegistrationQueueService::class)->call($registration);
        app(\App\Services\RmeService::class)->claim($rme, $doctor);
        $this->assertSame(VisitRegistration::QUEUE_IN_SERVICE, $registration->refresh()->queue_status);
        $rme->keluhan = 'Keluhan';
        $rme->diagnosis = 'Diagnosis';
        $rme->save();
        app(\App\Services\RmeService::class)->finalize($rme->refresh(), $doctor);
        $this->assertSame(VisitRegistration::QUEUE_COMPLETED, $registration->refresh()->queue_status);
    }

    public function test_cashier_actions_are_forbidden_to_doctors_and_closed_records_cannot_requeue(): void
    {
        [$registration, $doctor] = $this->reservation();
        $this->actingAs($doctor->user)->post(route('kasir.pendaftaran.registration.call', $registration))->assertForbidden();
        $registration->update(['queue_status' => VisitRegistration::QUEUE_COMPLETED]);
        $this->expectException(ValidationException::class);
        app(VisitRegistrationQueueService::class)->requeue($registration);
    }

    public function test_check_in_rolls_back_rme_and_attendance_when_linking_fails(): void
    {
        [$registration] = $this->reservation();
        $records = Mockery::mock(\App\Services\VisitRegistrationRecordService::class)->makePartial();
        $records->shouldReceive('linkRme')->andThrow(new \RuntimeException('forced link failure'));
        $this->app->instance(\App\Services\VisitRegistrationRecordService::class, $records);

        $this->expectException(\RuntimeException::class);
        try {
            app(VisitRegistrationQueueService::class)->checkIn($registration);
        } finally {
            $this->assertSame(0, Rme::count());
            $this->assertSame(VisitRegistration::ATTENDANCE_NOT_ARRIVED, $registration->refresh()->attendance_status);
            $this->assertNull($registration->id_rme);
        }
    }

    private function reservation(string $patientId = 'P1'): array
    {
        $doctor = $this->doctor('D'.substr($patientId, -1));
        $schedule = $this->schedule($doctor);
        $registration = app(\App\Services\VisitRegistrationRecordService::class)->create($this->patient($patientId), $doctor, $schedule, '2026-09-21');

        return [$registration, $doctor];
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active']);
    }

    private function doctor(string $id): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => $this->user('dokter')->id, 'spesialisasi' => 'umum']);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function schedule(Dokter $doctor, int $weekday = 1): DoctorPracticeSchedule
    {
        return app(DoctorScheduleService::class)->save($doctor, ['weekday' => $weekday, 'start_time' => '09:00', 'end_time' => '12:00']);
    }
}
