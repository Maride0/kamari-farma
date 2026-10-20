<?php

namespace Tests\Feature;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\VisitRegistration;
use App\Models\User;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationQueueService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PhoneReservationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:00:00', 'Asia/Jakarta'));
    }

    public function test_cashier_can_reserve_a_future_session_without_creating_an_rme(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 2, '09:00', '12:00');
        $patient = $this->patient('P1');

        $response = $this->actingAs($cashier)->post(route('kasir.pendaftaran.reservasi.store'), [
            'reservation_id_pasien' => $patient->id_pasien,
            'reservation_id_dokter' => $doctor->id_dokter,
            'service_date' => '2026-09-22',
            'doctor_practice_schedule_id' => $schedule->id,
        ]);

        $response->assertRedirect(route('kasir.pendaftaran.index'))->assertSessionHasNoErrors();
        $registration = VisitRegistration::firstOrFail();
        $this->assertSame(VisitRegistration::SOURCE_RESERVATION, $registration->source);
        $this->assertSame(VisitRegistration::ATTENDANCE_NOT_ARRIVED, $registration->attendance_status);
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $registration->queue_status);
        $this->assertNull($registration->id_rme);
        $this->assertSame(1, $registration->queue_number);
        $this->assertSame('2026-09-22', $registration->service_date->toDateString());
        $this->assertSame('09:00', $registration->session_start_at->format('H:i'));
        $this->assertSame('12:00', $registration->session_end_at->format('H:i'));
        $this->assertSame(0, Rme::count());
        $this->assertStringStartsWith('REG', $registration->id_registrasi);
    }

    public function test_reservations_share_queue_and_allow_different_doctors_on_same_date(): void
    {
        $service = app(\App\Services\VisitRegistrationRecordService::class);
        $doctorA = $this->doctor('D1');
        $doctorB = $this->doctor('D2');
        $scheduleA = $this->schedule($doctorA, 2, '09:00', '12:00');
        $scheduleB = $this->schedule($doctorB, 2, '09:00', '12:00');
        $patient = $this->patient('P1');
        $other = $this->patient('P2');

        $first = $service->create($patient, $doctorA, $scheduleA, '2026-09-22');
        $second = $service->create($other, $doctorA, $scheduleA, '2026-09-22');
        $differentDoctor = $service->create($patient, $doctorB, $scheduleB, '2026-09-22');

        $this->assertSame(1, $first->queue_number);
        $this->assertSame(2, $second->queue_number);
        $this->assertSame(1, $differentDoctor->queue_number);
    }

    public function test_walk_in_joins_the_same_session_queue_after_a_reservation(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 1, '09:00', '12:00');
        $reservation = app(\App\Services\VisitRegistrationRecordService::class)->create(
            $this->patient('P1'), $doctor, $schedule, '2026-09-21', VisitRegistration::SOURCE_RESERVATION,
            CarbonImmutable::now('Asia/Jakarta')
        );
        $walkIn = app(\App\Services\VisitRegistrationService::class)->register(
            $this->user('kasir'), $this->patient('P2')->id_pasien, $doctor->id_dokter
        );

        $this->assertSame(1, $reservation->queue_number);
        $this->assertSame(2, $walkIn->visitRegistration->queue_number);
    }

    public function test_duplicate_active_reservation_is_rejected(): void
    {
        $service = app(\App\Services\VisitRegistrationRecordService::class);
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 2);
        $patient = $this->patient('P1');
        $service->create($patient, $doctor, $schedule, '2026-09-22');

        $this->expectException(ValidationException::class);
        $service->create($patient, $doctor, $schedule, '2026-09-22');
    }

    public function test_server_rejects_wrong_doctor_schedule_weekday_and_ended_session(): void
    {
        $service = app(\App\Services\VisitRegistrationRecordService::class);
        $doctor = $this->doctor('D1');
        $otherDoctor = $this->doctor('D2');
        $schedule = $this->schedule($doctor, 2);
        $otherSchedule = $this->schedule($otherDoctor, 2);
        $patient = $this->patient('P1');

        try {
            $service->create($patient, $doctor, $otherSchedule, '2026-09-22');
            $this->fail('Expected schedule/doctor mismatch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('doctor_practice_schedule_id', $e->errors());
        }
        try {
            $service->create($patient, $doctor, $schedule, '2026-09-21');
            $this->fail('Expected weekday mismatch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('service_date', $e->errors());
        }

        $this->travelTo(CarbonImmutable::parse('2026-09-21 13:00:00', 'Asia/Jakarta'));
        $todaySchedule = $this->schedule($doctor, 1, '09:00', '12:00');
        try {
            $service->create($patient, $doctor, $todaySchedule, '2026-09-21', VisitRegistration::SOURCE_RESERVATION, CarbonImmutable::now('Asia/Jakarta'));
            $this->fail('Expected ended-session rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('service_date', $e->errors());
        }
    }

    public function test_overnight_future_reservation_preserves_session_occurrence(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 1, '22:00', '02:00');
        $registration = app(\App\Services\VisitRegistrationRecordService::class)
            ->create($this->patient('P1'), $doctor, $schedule, '2026-09-28');

        $this->assertSame('2026-09-28 22:00:00', $registration->session_start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-29 02:00:00', $registration->session_end_at->format('Y-m-d H:i:s'));
    }

    public function test_reservation_snapshot_and_list_survive_schedule_edit_or_deletion(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 2, '09:00', '12:00');
        $patient = $this->patient('P1');

        $this->actingAs($cashier)->post(route('kasir.pendaftaran.reservasi.store'), [
            'reservation_id_pasien' => $patient->id_pasien, 'reservation_id_dokter' => $doctor->id_dokter,
            'service_date' => '2026-09-22', 'doctor_practice_schedule_id' => $schedule->id,
        ])->assertRedirect();
        $registration = VisitRegistration::firstOrFail();
        $this->assertSame(1, $registration->queue_number);
        $schedule->update(['start_time' => '10:00', 'end_time' => '13:00']);
        $this->assertSame('09:00', $registration->refresh()->session_start_at->format('H:i'));
        $this->assertSame('12:00', $registration->session_end_at->format('H:i'));
        $this->actingAs($cashier)->getJson(route('kasir.pendaftaran.sessions', [
            'id_dokter' => $doctor->id_dokter,
            'service_date' => '2026-09-22',
        ]))->assertOk()->assertJsonPath('data.0.label', '09:00–12:00');
        $schedule->delete();

        $this->actingAs($cashier)->get(route('kasir.antrean.index'))
            ->assertOk()
            ->assertSee($registration->id_registrasi)
            ->assertSee('09:00–12:00')
            ->assertSee((string) $registration->queue_number);
        $this->assertNull($registration->refresh()->doctor_practice_schedule_id);
    }

    public function test_current_session_uses_start_inclusive_end_exclusive_boundaries(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 1, '09:00', '12:00');
        $service = app(\App\Services\VisitRegistrationRecordService::class);

        foreach (['08:00', '10:00'] as $time) {
            $this->travelTo(CarbonImmutable::parse('2026-09-21 '.$time, 'Asia/Jakarta'));
            $registration = $service->create($this->patient('P'.str_replace(':', '', $time)), $doctor, $schedule, '2026-09-21');
            $registration->update(['queue_status' => VisitRegistration::QUEUE_CANCELLED]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-09-21 12:00', 'Asia/Jakarta'));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->create($this->patient('P12'), $doctor, $schedule, '2026-09-21');
    }

    public function test_reservation_list_is_visible_to_cashier_and_non_cashier_cannot_create_one(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 2);
        $patient = $this->patient('P1');
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.reservasi.store'), [
            'reservation_id_pasien' => $patient->id_pasien, 'reservation_id_dokter' => $doctor->id_dokter,
            'service_date' => '2026-09-22', 'doctor_practice_schedule_id' => $schedule->id,
        ])->assertRedirect();

        $registration = VisitRegistration::latest('created_at')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-09-22 10:00', 'Asia/Jakarta'));
        $this->actingAs($cashier)->get(route('kasir.antrean.index'))
            ->assertOk()
            ->assertSee('Antrean')->assertSee('Belum Hadir')->assertSee('Menunggu')
            ->assertSee('Tandai Hadir')->assertDontSee('Panggil')
            ->assertSee('Konfirmasi Kehadiran')
            ->assertSee($patient->nama_pasien)
            ->assertSee($doctor->user->name)
            ->assertSee($registration->id_registrasi)
            ->assertSee('data-open-cancellation-modal', false)
            ->assertSee('data-cancel-url="'.route('kasir.pendaftaran.registration.cancel', $registration).'"', false)
            ->assertSee('data-patient="'.$patient->nama_pasien.'"', false)
            ->assertSee('data-doctor="'.$doctor->user->name.'"', false)
            ->assertSee('data-queue="'.\App\View\QueueNumber::forRegistrations([$registration])->format($registration).'"', false)
            ->assertSee('Batalkan Kunjungan?')
            ->assertSee('Pastikan data reservasi sesuai dengan pasien yang datang.')
            ->assertSee('data-check-in-url="'.route('kasir.pendaftaran.registration.check-in', $registration).'"', false);

        $this->travelTo(CarbonImmutable::parse('2026-09-22 10:00:00', 'Asia/Jakarta'));
        app(VisitRegistrationQueueService::class)->checkIn($registration);
        $this->actingAs($cashier)->get(route('kasir.antrean.index'))
            ->assertOk()->assertSee('Hadir')->assertSee('Panggil')->assertDontSee('Tandai Hadir');
        app(VisitRegistrationQueueService::class)->call($registration);
        $calledHtml = $this->actingAs($cashier)->get(route('kasir.antrean.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Lewati', $calledHtml);
        $this->assertSame(0, substr_count($calledHtml, 'data-cancel-url='));
        $this->actingAs($this->user('dokter'))->post(route('kasir.pendaftaran.reservasi.store'), [
            'reservation_id_pasien' => $patient->id_pasien, 'reservation_id_dokter' => $doctor->id_dokter,
            'service_date' => '2026-09-22', 'doctor_practice_schedule_id' => $schedule->id,
        ])->assertForbidden();
    }

    public function test_cashier_queue_groups_by_doctor_and_exact_session_occurrence(): void
    {
        $cashier = $this->user('kasir');
        $doctorA = $this->doctor('D-A');
        $doctorA->user->update(['name' => 'dr. Ario']);
        $doctorB = $this->doctor('D-B');
        $doctorB->user->update(['name' => 'dr. Raka']);
        $morning = $this->schedule($doctorA, 2, '08:00', '11:00');
        $afternoon = $this->schedule($doctorA, 2, '15:00', '18:00');
        $otherDoctorSession = $this->schedule($doctorB, 2, '08:00', '11:00');
        $patient = $this->patient('MARYAM');
        $records = app(VisitRegistrationRecordService::class);

        $first = $records->create($patient, $doctorA, $morning, '2026-09-22');
        $second = $records->create($patient, $doctorA, $afternoon, '2026-09-22');
        $third = $records->create($patient, $doctorB, $otherDoctorSession, '2026-09-22');

        $html = $this->actingAs($cashier)->get(route('kasir.antrean.index'))->assertOk()->getContent();

        $this->assertSame(3, substr_count($html, 'data-queue-group'));
        $this->assertSame(3, substr_count($html, '>'.$patient->nama_pasien.'</td>'));
        $this->assertSame(3, substr_count($html, '>001</td>'));
        $this->assertStringContainsString('dr. Ario', $html);
        $this->assertStringContainsString('dr. Raka', $html);
        $this->assertGreaterThanOrEqual(2, substr_count($html, '08:00–11:00'));
        $this->assertGreaterThanOrEqual(1, substr_count($html, '15:00–18:00'));
        $this->assertStringContainsString('22-09-2026', $html);
        $this->assertStringContainsString('data-registration-id="'.$first->id_registrasi.'"', $html);
        $this->assertStringContainsString('data-registration-id="'.$second->id_registrasi.'"', $html);
        $this->assertStringContainsString('data-registration-id="'.$third->id_registrasi.'"', $html);
        $this->assertStringNotContainsString('Tanggal / Jam</th>', $html);
        $this->assertStringNotContainsString('Pasien / Dokter</th>', $html);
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

    private function schedule(Dokter $doctor, int $weekday, string $start = '09:00', string $end = '12:00'): DoctorPracticeSchedule
    {
        return app(DoctorScheduleService::class)->save($doctor, ['weekday' => $weekday, 'start_time' => $start, 'end_time' => $end]);
    }
}
