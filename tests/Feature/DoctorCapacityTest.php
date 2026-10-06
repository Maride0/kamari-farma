<?php

namespace Tests\Feature;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationCapacityService;
use App\Services\VisitRegistrationRecordService;
use App\Services\VisitRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DoctorCapacityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:00:00', 'Asia/Jakarta'));
    }

    public function test_admin_can_configure_or_leave_standard_duration_unset(): void
    {
        $admin = $this->user('admin');
        $doctor = $this->doctor('D1');

        $this->actingAs($admin)->get(route('admin.dokter.edit', $doctor))
            ->assertOk()->assertSee('Durasi Layanan Standar')->assertSee('belum diatur');
        $this->actingAs($admin)->put(route('admin.dokter.update', $doctor), [
            'user_id' => $doctor->user_id,
            'spesialisasi' => 'umum',
            'standard_service_duration_minutes' => 20,
        ])->assertRedirect();
        $this->assertSame(20, $doctor->refresh()->standard_service_duration_minutes);

        $this->actingAs($admin)->put(route('admin.dokter.update', $doctor), [
            'user_id' => $doctor->user_id,
            'spesialisasi' => 'umum',
            'standard_service_duration_minutes' => null,
        ])->assertRedirect();
        $this->assertNull($doctor->refresh()->standard_service_duration_minutes);
    }

    public function test_standard_duration_validation_rejects_zero_negative_and_non_numeric_values(): void
    {
        $doctor = $this->doctor('D1');
        foreach ([0, -1, 'abc', 1441] as $value) {
            $this->actingAs($this->user('admin'))->put(route('admin.dokter.update', $doctor), [
                'user_id' => $doctor->user_id,
                'spesialisasi' => 'umum',
                'standard_service_duration_minutes' => $value,
            ])->assertSessionHasErrors('standard_service_duration_minutes');
        }
    }

    public function test_capacity_uses_floor_and_handles_overnight_sessions(): void
    {
        $capacity = app(VisitRegistrationCapacityService::class);
        $doctor = $this->doctor('D1', 15);
        $this->assertSame(12, $capacity->capacity($doctor, $this->time('09:00'), $this->time('12:00')));
        $doctor->standard_service_duration_minutes = 20;
        $this->assertSame(6, $capacity->capacity($doctor, $this->time('09:00'), $this->time('11:00')));
        $doctor->standard_service_duration_minutes = 15;
        $this->assertSame(4, $capacity->capacity($doctor, $this->time('09:00'), $this->time('10:10')));
        $this->assertSame(16, $capacity->capacity($doctor, $this->time('2026-09-21 22:00'), $this->time('2026-09-22 02:00')));
    }

    public function test_unconfigured_duration_does_not_claim_or_enforce_capacity(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 1, '11:00', '11:30');
        $registration = app(VisitRegistrationRecordService::class)->create($this->patient('P1'), $doctor, $schedule, '2026-09-21');
        $this->assertSame(1, $registration->queue_number);
        $this->assertNull(app(VisitRegistrationCapacityService::class)->describe($doctor, $schedule, $registration->session_start_at, $registration->session_end_at)['capacity']);
    }

    public function test_capacity_counts_only_consuming_states_and_excludes_cancelled_and_no_show(): void
    {
        $doctor = $this->doctor('D1', 10);
        $schedule = $this->schedule($doctor, 1, '11:00', '12:00');
        $records = app(VisitRegistrationRecordService::class);
        $states = [VisitRegistration::QUEUE_WAITING, VisitRegistration::QUEUE_CALLED, VisitRegistration::QUEUE_SKIPPED, VisitRegistration::QUEUE_IN_SERVICE, VisitRegistration::QUEUE_COMPLETED];
        foreach ($states as $index => $state) {
            $registration = $records->create($this->patient('P'.($index + 1)), $doctor, $schedule, '2026-09-21');
            $registration->update(['queue_status' => $state]);
        }
        foreach ([VisitRegistration::QUEUE_CANCELLED, VisitRegistration::QUEUE_NO_SHOW] as $index => $state) {
            $registration = $records->create($this->patient('X'.$index), $doctor, $schedule, '2026-09-21');
            $registration->update(['queue_status' => $state]);
        }
        $this->assertSame(5, app(VisitRegistrationCapacityService::class)->used($doctor, $schedule, $this->time('11:00'), $this->time('12:00')));
    }

    public function test_estimated_capacity_does_not_reject_reservations_or_walk_ins(): void
    {
        $doctor = $this->doctor('D1', 30);
        $schedule = $this->schedule($doctor, 1, '09:00', '12:00');
        $records = app(VisitRegistrationRecordService::class);
        for ($number = 1; $number <= 7; $number++) {
            $registration = $records->create($this->patient('P'.$number), $doctor, $schedule, '2026-09-21');
            $this->assertSame($number, $registration->queue_number);
            $availability = app(VisitRegistrationCapacityService::class)->describe($doctor, $schedule, $registration->session_start_at, $registration->session_end_at);
            $this->assertSame(6, $availability['capacity']);
            $this->assertSame($number > 6, $availability['exceeded']);
        }
        $rme = app(VisitRegistrationService::class)->register($this->user('kasir'), $this->patient('P8')->id_pasien, $doctor->id_dokter);
        $this->assertSame(8, $rme->visitRegistration->queue_number);
        $this->assertSame(8, VisitRegistration::count());
        $this->assertSame(1, Rme::count());
        $this->actingAs($this->user('kasir'))->getJson(route('kasir.pendaftaran.sessions', [
            'id_dokter' => $doctor->id_dokter, 'service_date' => '2026-09-21',
        ]))->assertOk()->assertJsonPath('data.0.capacity.exceeded', true)
            ->assertJsonPath('data.0.capacity.warning', 'Kapasitas estimasi sesi telah terlampaui.');
        $this->get(route('kasir.pendaftaran.index'))->assertOk()
            ->assertSee('Kapasitas estimasi sesi telah terlampaui.')
            ->assertDontSee('option.disabled = item.capacity.full', false);
    }

    public function test_walk_in_endpoint_accepts_patients_below_at_and_above_estimate(): void
    {
        $doctor = $this->doctor('D1', 30);
        $schedule = $this->schedule($doctor, 1, '09:00', '12:00');
        $this->actingAs($this->user('kasir'));
        for ($number = 1; $number <= 7; $number++) {
            $this->post(route('kasir.pendaftaran.store'), [
                'id_pasien' => $this->patient('P'.$number)->id_pasien,
                'id_dokter' => $doctor->id_dokter,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $registration = VisitRegistration::where('id_pasien', 'P'.$number)->firstOrFail();
            $this->assertSame($number, $registration->queue_number);
            $this->assertSame($schedule->id, $registration->doctor_practice_schedule_id);
        }
        $this->assertSame(7, Rme::count());
        $this->assertSame(7, VisitRegistration::count());
    }

    public function test_reservation_endpoint_accepts_estimate_overflow_and_unconfigured_sessions(): void
    {
        $doctor = $this->doctor('D1', 180);
        $schedule = $this->schedule($doctor, 2, '09:00', '12:00');
        $this->actingAs($this->user('kasir'));
        for ($number = 1; $number <= 3; $number++) {
            $this->post(route('kasir.pendaftaran.reservasi.store'), [
                'reservation_id_pasien' => $this->patient('P'.$number)->id_pasien,
                'reservation_id_dokter' => $doctor->id_dokter,
                'service_date' => '2026-09-22', 'doctor_practice_schedule_id' => $schedule->id,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($number, VisitRegistration::where('id_pasien', 'P'.$number)->firstOrFail()->queue_number);
        }
        $doctor->update(['standard_service_duration_minutes' => null]);
        $this->getJson(route('kasir.pendaftaran.sessions', ['id_dokter' => $doctor->id_dokter, 'service_date' => '2026-09-22']))
            ->assertOk()->assertJsonPath('data.0.capacity.used', 3)
            ->assertJsonPath('data.0.capacity.exceeded', false)->assertJsonPath('data.0.capacity.warning', null);
    }

    public function test_session_lookup_reports_capacity_used_remaining_and_unconfigured_state(): void
    {
        $doctor = $this->doctor('D1', 15);
        $schedule = $this->schedule($doctor, 2, '09:00', '12:00');
        app(VisitRegistrationRecordService::class)->create($this->patient('P1'), $doctor, $schedule, '2026-09-22');
        $payload = $this->actingAs($this->user('kasir'))->getJson(route('kasir.pendaftaran.sessions', [
            'id_dokter' => $doctor->id_dokter, 'service_date' => '2026-09-22',
        ]))->assertOk()->json('data.0');
        $this->assertSame(12, $payload['capacity']['capacity']);
        $this->assertSame(1, $payload['capacity']['used']);
        $this->assertSame(11, $payload['capacity']['remaining']);
        $doctor->update(['standard_service_duration_minutes' => null]);
        $payload = $this->actingAs($this->user('kasir'))->getJson(route('kasir.pendaftaran.sessions', [
            'id_dokter' => $doctor->id_dokter, 'service_date' => '2026-09-22',
        ]))->assertOk()->json('data.0');
        $this->assertFalse($payload['capacity']['configured']);
        $this->assertNull($payload['capacity']['capacity']);
        $this->assertFalse($payload['capacity']['exceeded']);
        $this->assertNull($payload['capacity']['warning']);
    }

    public function test_cancelled_registration_releases_capacity_without_reusing_queue_number(): void
    {
        $doctor = $this->doctor('D1', 15);
        $schedule = $this->schedule($doctor, 1, '11:00', '12:00');
        $records = app(VisitRegistrationRecordService::class);
        $first = $records->create($this->patient('P1'), $doctor, $schedule, '2026-09-21');
        $first->update(['queue_status' => VisitRegistration::QUEUE_CANCELLED]);
        $second = $records->create($this->patient('P2'), $doctor, $schedule, '2026-09-21');
        $this->assertSame(2, $second->queue_number);
        $this->assertSame(1, app(VisitRegistrationCapacityService::class)->used($doctor, $schedule, $this->time('11:00'), $this->time('12:00')));
    }

    public function test_different_doctors_and_sessions_have_independent_capacity(): void
    {
        $doctor = $this->doctor('D1', 180);
        $other = $this->doctor('D2', 180);
        $morning = $this->schedule($doctor, 1, '09:00', '12:00');
        $afternoon = $this->schedule($doctor, 1, '13:00', '16:00');
        $otherSchedule = $this->schedule($other, 1, '09:00', '12:00');
        $records = app(VisitRegistrationRecordService::class);
        $records->create($this->patient('P1'), $doctor, $morning, '2026-09-21');
        $this->assertSame(1, $records->create($this->patient('P2'), $doctor, $afternoon, '2026-09-21')->queue_number);
        $this->assertSame(1, $records->create($this->patient('P3'), $other, $otherSchedule, '2026-09-21')->queue_number);
    }

    public function test_existing_registration_snapshot_is_not_rewritten_when_schedule_is_edited(): void
    {
        $doctor = $this->doctor('D1', 15);
        $schedule = $this->schedule($doctor, 1, '09:00', '12:00');
        $registration = app(VisitRegistrationRecordService::class)->create($this->patient('P1'), $doctor, $schedule, '2026-09-21');
        $edited = app(DoctorScheduleService::class)->save($doctor, ['weekday' => 1, 'start_time' => '10:00', 'end_time' => '13:00'], $schedule->id);
        $this->assertSame('09:00', $registration->refresh()->session_start_at->format('H:i'));
        $this->assertSame('12:00', $registration->session_end_at->format('H:i'));
        $availability = app(VisitRegistrationCapacityService::class)->describe($doctor->refresh(), $edited, $this->time('10:00'), $this->time('13:00'));
        $this->assertSame(0, $availability['used']);
        $second = app(VisitRegistrationRecordService::class)->create($this->patient('P2'), $doctor, $edited, '2026-09-21');
        $this->assertSame(2, $second->queue_number);
        $this->assertSame('09:00', $second->session_start_at->format('H:i'));
        $this->assertSame('12:00', $second->session_end_at->format('H:i'));
    }

    public function test_walk_in_uses_preserved_occurrence_bounds_after_schedule_edit(): void
    {
        $doctor = $this->doctor('D1');
        $schedule = $this->schedule($doctor, 1, '09:00', '12:00');
        app(VisitRegistrationRecordService::class)->create($this->patient('P1'), $doctor, $schedule, '2026-09-21');
        app(DoctorScheduleService::class)->save($doctor, ['weekday' => 1, 'start_time' => '10:00', 'end_time' => '13:00'], $schedule->id);

        $this->travelTo($this->time('09:30'));
        $early = app(VisitRegistrationService::class)->register($this->user('kasir'), $this->patient('P2')->id_pasien, $doctor->id_dokter);
        $this->assertSame('09:00', $early->visitRegistration->session_start_at->format('H:i'));

        $this->travelTo($this->time('12:30'));
        $this->expectException(ValidationException::class);
        app(VisitRegistrationService::class)->register($this->user('kasir'), $this->patient('P3')->id_pasien, $doctor->id_dokter);
    }

    private function time(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse(str_contains($time, '-') ? $time : '2026-09-21 '.$time, config('app.timezone'));
    }

    private function doctor(string $id, ?int $duration = null): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => $this->user('dokter')->id, 'spesialisasi' => 'umum', 'standard_service_duration_minutes' => $duration]);
    }

    private function schedule(Dokter $doctor, int $weekday, string $start = '09:00', string $end = '12:00'): DoctorPracticeSchedule
    {
        return app(DoctorScheduleService::class)->save($doctor, ['weekday' => $weekday, 'start_time' => $start, 'end_time' => $end]);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active', 'email_verified_at' => now()]);
    }
}
