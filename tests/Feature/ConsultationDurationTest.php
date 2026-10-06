<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\ConsultationDurationService;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsultationDurationTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private Rme $rme;

    private VisitRegistration $registration;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:00:00', 'Asia/Jakarta'));
        $this->doctor = Dokter::create([
            'id_dokter' => 'DT', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id,
            'spesialisasi' => 'umum', 'standard_service_duration_minutes' => 20,
        ]);
        $patient = Pasien::create(['id_pasien' => 'PT', 'no_rm' => 'PT', 'nama_pasien' => 'Pasien Timer', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $schedule = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']);
        $this->registration = app(VisitRegistrationRecordService::class)->create($patient, $this->doctor, $schedule, '2026-09-21');
        $this->rme = Rme::create([
            'id_rme' => 'RT', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => '2026-09-21', 'registered_at' => now()->subHour(), 'status_rme' => Rme::STATUS_CLAIMED,
            'keluhan' => 'Keluhan', 'diagnosis_text' => 'Diagnosis',
        ]);
        $this->registration->update(['id_rme' => $this->rme->id_rme, 'queue_status' => VisitRegistration::QUEUE_IN_SERVICE, 'started_at' => now()->subMinutes(5)]);
    }

    public function test_timer_uses_persisted_start_and_doctor_estimate_across_refresh(): void
    {
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.rme.show', $this->rme))
            ->assertOk()->assertSee('05:00')->assertSee('Estimasi: ±20 menit')
            ->assertViewHas('consultationDuration', fn ($data) => $data['running'] && $data['elapsed_seconds'] === 300
                && $data['started_at'] === $this->registration->started_at->toIso8601String());
        $this->travel(2)->minutes();
        $this->get(route('dokter.ui.rme.show', $this->rme))->assertOk()->assertSee('07:00');
        $this->assertSame('09:55', $this->registration->refresh()->started_at->format('H:i'));
    }

    public function test_threshold_states_include_exact_eighty_and_one_hundred_percent(): void
    {
        foreach ([959 => 'normal', 960 => 'approaching', 1199 => 'approaching', 1200 => 'exceeded', 3600 => 'exceeded'] as $elapsed => $state) {
            $this->registration->update(['started_at' => now()->subSeconds($elapsed)]);
            $data = app(ConsultationDurationService::class)->describe($this->rme->fresh());
            $this->assertSame($elapsed, $data['elapsed_seconds']);
            $this->assertSame($state, $data['state']);
        }
    }

    public function test_exceeded_timer_is_read_only_and_does_not_block_edit_or_finalization(): void
    {
        $this->registration->update(['started_at' => now()->subHour()]);
        $before = $this->registration->fresh()->getAttributes();
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.rme.show', $this->rme))->assertOk()
            ->assertViewHas('consultationDuration', fn ($data) => $data['state'] === 'exceeded');
        $this->assertSame($before, $this->registration->fresh()->getAttributes());
        $this->assertSame(Rme::STATUS_CLAIMED, $this->rme->fresh()->status_rme);
        $this->put(route('dokter.ui.rme.update', $this->rme), ['keluhan' => 'Tetap dapat diubah'])->assertSessionHasNoErrors();
        $this->post(route('dokter.ui.rme.finalize', $this->rme))->assertSessionHasNoErrors();
        $this->assertSame(Rme::STATUS_FINAL, $this->rme->refresh()->status_rme);
        $this->assertSame(VisitRegistration::QUEUE_COMPLETED, $this->registration->refresh()->queue_status);
        $data = app(ConsultationDurationService::class)->describe($this->rme->fresh());
        $this->assertFalse($data['running']);
        $this->travel(10)->minutes();
        $this->assertSame($data['elapsed_seconds'], app(ConsultationDurationService::class)->describe($this->rme->fresh())['elapsed_seconds']);
    }

    public function test_legacy_missing_registration_or_start_has_graceful_fallback(): void
    {
        $this->registration->update(['started_at' => null]);
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.rme.show', $this->rme))->assertOk()->assertSee('Durasi tidak tersedia');
        $this->registration->delete();
        $this->get(route('dokter.ui.rme.show', $this->rme))->assertOk()->assertSee('Durasi tidak tersedia');
    }

    public function test_unconfigured_duration_has_elapsed_time_without_threshold(): void
    {
        $this->doctor->update(['standard_service_duration_minutes' => null]);
        $this->registration->update(['started_at' => now()->subHours(2)]);
        $data = app(ConsultationDurationService::class)->describe($this->rme->fresh());
        $this->assertNull($data['estimate_minutes']);
        $this->assertSame('normal', $data['state']);
        $this->assertSame(7200, $data['elapsed_seconds']);
    }

    public function test_completed_visit_without_end_timestamp_does_not_run_timer(): void
    {
        $this->registration->update(['queue_status' => VisitRegistration::QUEUE_COMPLETED]);
        $data = app(ConsultationDurationService::class)->describe($this->rme->fresh());
        $this->assertFalse($data['running']);
        $this->assertNull($data['elapsed_seconds']);
    }

    public function test_doctor_and_role_authorization_remain_enforced(): void
    {
        $other = User::factory()->create(['role' => 'dokter', 'status' => 'active']);
        Dokter::create(['id_dokter' => 'OTHER', 'user_id' => $other->id, 'spesialisasi' => 'umum']);
        $this->actingAs($other)->get(route('dokter.ui.rme.show', $this->rme))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']))
            ->get(route('dokter.ui.rme.show', $this->rme))->assertForbidden();
    }
}
