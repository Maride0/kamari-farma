<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\RmeService;
use App\Services\VisitRegistrationQueueService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DoctorOperationalDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private $morning;

    private $afternoon;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 11:00', 'Asia/Jakarta'));
        $this->doctor = $this->doctor('DKT001');
        $schedules = app(DoctorScheduleService::class);
        $this->morning = $schedules->save($this->doctor, ['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
        $this->afternoon = $schedules->save($this->doctor, ['weekday' => 2, 'start_time' => '13:00', 'end_time' => '16:00']);
        $this->actingAs($this->doctor->user);
    }

    private function doctor(string $id): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
    }

    private function row(bool $arrived = true, $schedule = null, ?Dokter $doctor = null): VisitRegistration
    {
        $doctor ??= $this->doctor;
        $schedule ??= $this->morning;
        $clock = CarbonImmutable::now();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 '.$schedule->start_time, 'Asia/Jakarta')->addMinutes(30));
        $id = 'DOCTOR-'.++$this->sequence;
        $patient = Pasien::create(['id_pasien' => $id, 'no_rm' => 'RM-'.$id, 'nama_pasien' => 'Patient '.$id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $row = app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, '2026-10-20');
        if ($arrived) {
            app(VisitRegistrationQueueService::class)->checkIn($row);
        }
        $this->travelTo($clock);

        return $row->refresh();
    }

    private function page()
    {
        return $this->get(route('dokter.ui.dashboard'))->assertOk();
    }

    public function test_only_owned_arrived_operational_registrations_appear_and_rows_are_informational(): void
    {
        $waiting = $this->row();
        $absent = $this->row(false);
        $excluded = [$absent];
        foreach (['skipped', 'completed', 'cancelled', 'no_show'] as $status) {
            $row = $this->row();
            $row->update(['queue_status' => $status]);
            $excluded[] = $row;
        }
        $otherDoctor = $this->doctor('DKT002');
        $otherSchedule = app(DoctorScheduleService::class)->save($otherDoctor, ['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
        $excluded[] = $this->row(doctor: $otherDoctor, schedule: $otherSchedule);
        $legacy = Rme::create(['id_rme' => 'UNLINKED', 'id_dokter' => $this->doctor->id_dokter, 'id_pasien' => $waiting->id_pasien, 'tgl_kunjungan' => today(), 'status_rme' => 'draft']);
        $response = $this->page()->assertSee('D01A001')->assertSee('RM-DOCTOR-1')->assertSee('Menunggu');
        $this->assertSame([$waiting->id_registrasi], $response->viewData('queueItems')->pluck('id_registrasi')->all());
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//*[@data-doctor-operational-queue]//form')->length);
        $this->assertSame(0, $xpath->query('//form[@data-next-examination]')->length);
        $this->assertStringContainsString(route('dokter.ui.antrian.index'), $response->getContent());
        $this->assertSame('draft', $legacy->refresh()->status_rme);
    }

    public function test_called_patient_has_priority_over_waiting_earlier_session(): void
    {
        $waiting = $this->row();
        $called = $this->row(schedule: $this->afternoon);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 14:30', 'Asia/Jakarta'));
        app(VisitRegistrationQueueService::class)->call($called);
        $response = $this->page()->assertSee('Dipanggil')->assertSee('D01B001');
        $this->assertSame($called->id_registrasi, $response->viewData('nextPatient')->id_registrasi);
        $this->assertSame($called->id_registrasi, $response->viewData('queueItems')->first()->id_registrasi);
        $this->assertStringContainsString('action="'.route('dokter.ui.rme.claim', $called->rme).'"', $response->getContent());
        $response->assertSee('Periksa Pasien');
        $this->assertStringContainsString(route('dokter.ui.antrian.index'), $response->getContent());
    }

    public function test_dashboard_shortcut_is_a_csrf_post_and_get_is_read_only(): void
    {
        $called = $this->row();
        app(VisitRegistrationQueueService::class)->call($called);
        $before = $this->lifecycleSnapshot();
        $response = $this->page()->assertSee('Periksa Pasien')->assertSee('Lihat Semua Antrean');
        $this->assertSame($before, $this->lifecycleSnapshot());

        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $forms = $xpath->query('//form[@data-next-examination]');
        $this->assertSame(1, $forms->length);
        $form = $forms->item(0);
        $this->assertSame('POST', strtoupper($form->getAttribute('method')));
        $this->assertSame(route('dokter.ui.rme.claim', $called->rme), $form->getAttribute('action'));
        $tokens = $xpath->query('.//input[@name="_token"]', $form);
        $this->assertSame(1, $tokens->length);
        $this->assertSame(csrf_token(), $tokens->item(0)->getAttribute('value'));
        $this->get(route('dokter.ui.rme.claim', $called->rme))->assertStatus(405);
        $this->assertSame($before, $this->lifecycleSnapshot());

        $this->post(route('dokter.ui.rme.claim', $called->rme))
            ->assertSessionHasNoErrors()->assertRedirect(route('dokter.ui.rme.show', $called->rme));
        $this->assertSame('claimed', $called->rme->fresh()->status_rme);
        $this->assertSame('in_service', $called->fresh()->queue_status);
        $started = $this->lifecycleSnapshot();
        $this->post(route('dokter.ui.rme.claim', $called->rme))
            ->assertSessionHasNoErrors()->assertRedirect(route('dokter.ui.rme.show', $called->rme));
        $this->assertSame($started, $this->lifecycleSnapshot());
        $this->page()->assertSee('Lanjutkan Pemeriksaan')->assertDontSee('Periksa Pasien');
        $this->assertSame($started, $this->lifecycleSnapshot());
    }

    public function test_stale_dashboard_submissions_reject_expired_skipped_and_cancelled_patients(): void
    {
        foreach (['expired', 'skipped', 'cancelled'] as $state) {
            $this->travelTo(CarbonImmutable::parse('2026-10-20 11:00', 'Asia/Jakarta'));
            $called = $this->row();
            app(VisitRegistrationQueueService::class)->call($called);
            $this->page()->assertSee('Periksa Pasien');
            if ($state === 'expired') {
                $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00', 'Asia/Jakarta'));
            } else {
                $called->update(['queue_status' => $state]);
            }
            $before = $this->lifecycleSnapshot();
            $this->page()->assertDontSee('Periksa Pasien');
            $this->post(route('dokter.ui.rme.claim', $called->rme))->assertSessionHasErrors('claim');
            $this->assertSame($before, $this->lifecycleSnapshot());
            // Retire this synthetic registration before the next scenario.
            $called->update(['queue_status' => 'cancelled']);
        }
    }

    public function test_wrong_doctor_and_busy_doctor_cannot_use_a_stale_dashboard_shortcut(): void
    {
        $called = $this->row();
        app(VisitRegistrationQueueService::class)->call($called);
        $this->page()->assertSee('Periksa Pasien');
        $other = $this->doctor('OTHER');
        $before = $this->lifecycleSnapshot();
        $this->actingAs($other->user)->post(route('dokter.ui.rme.claim', $called->rme))->assertSessionHasErrors('claim');
        $this->assertSame($before, $this->lifecycleSnapshot());

        $this->actingAs($this->doctor->user);
        $current = $this->row();
        Rme::create(['id_rme' => 'UNRESOLVED-CURRENT', 'id_pasien' => $current->id_pasien,
            'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => today()->subDay(), 'status_rme' => 'claimed']);
        $before = $this->lifecycleSnapshot();
        $this->page()->assertSee('Lanjutkan Pemeriksaan')->assertDontSee('Periksa Pasien');
        $this->post(route('dokter.ui.rme.claim', $called->rme))->assertSessionHasErrors('claim');
        $this->assertSame($before, $this->lifecycleSnapshot());
    }

    private function lifecycleSnapshot(): array
    {
        return [
            Rme::orderBy('id_rme')->get()->toArray(),
            VisitRegistration::orderBy('id_registrasi')->get()->toArray(),
        ];
    }

    public function test_session_heads_follow_effective_queue_position_and_session_chronology_not_rme_creation(): void
    {
        $first = $this->row();
        $second = $this->row();
        $laterSession = $this->row();
        $queue = app(VisitRegistrationQueueService::class);
        $queue->call($first);
        $queue->skip($first);
        $queue->requeue($first);
        $second->rme->forceFill(['created_at' => '2027-01-01'])->save();
        $laterSession->rme->forceFill(['created_at' => '2000-01-01'])->save();
        $this->assertNull($this->page()->viewData('nextPatient'));
        $queue->call($second);
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $response = $this->page();
        $this->assertSame($second->id_registrasi, $response->viewData('nextPatient')->id_registrasi);
        $this->assertSame([$second->id_registrasi, $first->id_registrasi, $laterSession->id_registrasi], $response->viewData('queueItems')->pluck('id_registrasi')->all());
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
        $this->get(route('dokter.ui.antrian.index'))->assertOk()->assertSee('D01A002')->assertSee('D01A003');
    }

    public function test_current_examination_replaces_new_patient_action_after_called_claim(): void
    {
        $current = $this->row();
        $waiting = $this->row();
        app(VisitRegistrationQueueService::class)->call($current);
        app(RmeService::class)->claim($current->rme, $this->doctor);
        $response = $this->page()->assertSee('Lanjutkan Pemeriksaan')->assertSee('data-current-examination', false);
        $this->assertTrue($response->viewData('doctorExamining'));
        $this->assertNull($response->viewData('nextPatient'));
        $this->assertStringNotContainsString('data-next-examination', $response->getContent());
        $this->assertSame('in_service', $current->refresh()->queue_status);
        $this->assertSame('waiting', $waiting->refresh()->queue_status);
    }

    public function test_legacy_claimed_rme_also_blocks_new_dashboard_examination(): void
    {
        $waiting = $this->row();
        Rme::create(['id_rme' => 'LEGACY-CURRENT', 'id_pasien' => $waiting->id_pasien, 'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => today()->subDay(), 'status_rme' => 'claimed']);
        $response = $this->page()->assertSee('Lanjutkan Pemeriksaan');
        $this->assertNull($response->viewData('nextPatient'));
        $this->assertStringNotContainsString('data-next-examination', $response->getContent());
    }
}
