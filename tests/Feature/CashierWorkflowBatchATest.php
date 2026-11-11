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

class CashierWorkflowBatchATest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private $schedule;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']));
        $this->doctor = $this->doctor('DKT001');
        $this->schedule = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
    }

    private function doctor(string $id): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active', 'name' => 'Dokter '.$id])->id]);
    }

    private function row(bool $arrived = false, ?Dokter $doctor = null, $schedule = null, string $date = '2026-10-20'): VisitRegistration
    {
        $doctor ??= $this->doctor;
        $schedule ??= $doctor->id_dokter === $this->doctor->id_dokter ? $this->schedule
            : app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
        $id = 'BATCH-'.++$this->sequence;
        $patient = Pasien::create(['id_pasien' => $id, 'no_rm' => 'RM-'.$id, 'nama_pasien' => 'Pasien '.$id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $row = app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, $date);
        if ($arrived) {
            app(VisitRegistrationQueueService::class)->checkIn($row);
        }

        return $row->refresh();
    }

    private function rowHtml(string $html, VisitRegistration $row): string
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $node = (new \DOMXPath($dom))->query('//tr[@data-registration-id="'.$row->id_registrasi.'"]')->item(0);
        $this->assertNotNull($node);

        return $dom->saveHTML($node);
    }

    public function test_antrean_kpis_use_full_operational_scope_without_expired_absent_reservations(): void
    {
        $this->row(true);
        $called = $this->row(true);
        $called->update(['queue_status' => 'called']);
        $examining = $this->row(true);
        $examining->update(['queue_status' => 'in_service']);
        $this->row();
        $future = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 2, 'start_time' => '13:00', 'end_time' => '16:00']);
        $this->row(schedule: $future);
        $ended = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 2, 'start_time' => '07:00', 'end_time' => '08:00']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 07:30', 'Asia/Jakarta'));
        $this->row(schedule: $ended);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', 'Asia/Jakarta'));
        $counts = $this->get(route('kasir.antrean.index'))->assertOk()->viewData('queueKpis');
        foreach (['waiting' => 1, 'called' => 1, 'examining' => 1, 'absent' => 2] as $key => $expected) {
            $this->assertSame($expected, (int) $counts->$key);
        }
    }

    public function test_antrean_kpis_include_active_overnight_occurrence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-20 01:59', 'Asia/Jakarta'));
        $night = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 1, 'start_time' => '22:00', 'end_time' => '02:00']);
        $this->row(true, schedule: $night, date: '2026-10-19');
        $this->row(schedule: $night, date: '2026-10-19');
        $counts = $this->get(route('kasir.antrean.index'))->assertOk()->viewData('queueKpis');
        $this->assertSame(1, (int) $counts->waiting);
        $this->assertSame(1, (int) $counts->absent);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'Asia/Jakarta'));
        $counts = $this->get(route('kasir.antrean.index'))->assertOk()->viewData('queueKpis');
        $this->assertSame(0, (int) $counts->waiting);
        $this->assertSame(0, (int) $counts->absent);
    }

    public function test_queue_is_separate_from_intake_and_dashboard_reuses_hidden_checkin_confirmation(): void
    {
        $row = $this->row();
        $queue = $this->get(route('kasir.antrean.index'))->assertOk()->assertSee('D01A001')->assertSee('data-queue-doctor="DKT001"', false)->assertSee('data-queue-group', false)->assertSee('Tandai Hadir')->assertDontSee('Waktu Masuk');
        $this->assertStringContainsString('data-open-attendance-modal', $this->rowHtml($queue->getContent(), $row));
        $this->get(route('kasir.pendaftaran.index'))->assertOk()->assertSee('Datang Langsung')->assertSee('Reservasi')->assertDontSee('id="queue-section"', false)->assertDontSee('data-registration-id', false);
        $dashboard = $this->get(route('kasir.dashboard'))->assertOk()->assertDontSee('data-reservation-checkin-card', false)->assertSee('data-open-attendance-modal', false)->assertSee('No. RM')->assertSee('RM-BATCH-1')->assertSee('Pasien BATCH-1')->assertSee('Dokter DKT001')->assertSee('20-10-2026')->assertSee('09:00')->assertSee('12:00')->assertSee('D01A001')->assertSee('Belum Hadir • Menunggu');
        $this->assertStringContainsString('href="'.route('kasir.antrean.index').'"', $dashboard->getContent());
        foreach ([$dashboard, $queue] as $response) {
            $dom = new \DOMDocument;
            @$dom->loadHTML($response->getContent());
            $xpath = new \DOMXPath($dom);
            $this->assertSame(1, $xpath->query('//div[@id="attendance-confirmation-modal" and contains(@class,"hidden")]')->length);
            $this->assertSame(1, $xpath->query('//form[@data-attendance-form and @data-queue-action and @method="POST"]')->length);
            $trigger = $xpath->query('//button[@data-open-attendance-modal]')->item(0);
            $this->assertSame(route('kasir.pendaftaran.registration.check-in', $row), $trigger->getAttribute('data-check-in-url'));
            $this->assertSame('RM-BATCH-1', $trigger->getAttribute('data-rm'));
            $this->assertSame($row->id_registrasi, $trigger->getAttribute('data-registration-id'));
            $this->assertSame('button', $trigger->getAttribute('type'));
        }

    }

    public function test_expired_reservations_leave_active_views_without_mutating_records(): void
    {
        $absent = $this->row();
        $arrived = $this->row(true);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00', 'Asia/Jakarta'));
        $before = $this->clinicalState();
        $queue = $this->get(route('kasir.antrean.index'))->assertOk();
        foreach ([$absent, $arrived] as $registration) {
            $this->assertNotContains($registration->id_registrasi, $queue->viewData('reservations')->modelKeys());
            $queue->assertDontSee('data-registration-id="'.$registration->id_registrasi.'"', false);
        }
        $dashboard = $this->get(route('kasir.dashboard'))->assertOk();
        $this->assertNotContains($absent->id_registrasi, $dashboard->viewData('attentionRows')->pluck('id_registrasi')->all());
        $this->assertStringNotContainsString('data-reservation-checkin-card', $dashboard->getContent());
        $this->assertSame($before, $this->clinicalState());
        $this->assertDatabaseCount('visit_registrations', 2);
        $this->assertDatabaseCount('rmes', 1);
    }

    public function test_expired_registration_posts_are_rejected_without_clinical_mutation(): void
    {
        $absent = $this->row();
        $arrived = $this->row(true);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00', 'Asia/Jakarta'));
        $before = $this->clinicalState();
        foreach (['check-in' => $absent, 'cancel' => $absent, 'call' => $arrived] as $action => $registration) {
            $this->app['session']->forget('errors');
            $response = $this->post(route('kasir.pendaftaran.registration.'.$action, $registration))
                ->assertSessionHasErrors('registration');
            if ($action === 'call') {
                $response->assertSessionHasErrors(['registration' => 'Sesi praktik sudah selesai.']);
            }
            $this->assertSame($before, $this->clinicalState());
        }
        $this->assertNull($absent->fresh()->id_rme);
        $this->assertSame('waiting', $arrived->fresh()->queue_status);
    }

    public function test_future_reservation_is_not_expired(): void
    {
        $schedule = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 2, 'start_time' => '13:00', 'end_time' => '15:30']);
        $row = $this->row(schedule: $schedule);
        $this->assertFalse($row->isExpiredReservation());
        $html = $this->get(route('kasir.antrean.index'))->assertOk()->getContent();
        $future = $this->rowHtml($html, $row);
        $this->assertStringContainsString('Belum Hadir • Menunggu', $future);
        $this->assertStringNotContainsString('Sesi Habis', $future);
    }

    public function test_overnight_end_is_exclusive_and_unstarted_examinations_are_rejected(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-19 23:00', 'Asia/Jakarta'));
        $night = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 1, 'start_time' => '22:00', 'end_time' => '02:00']);
        $absent = $this->row(schedule: $night, date: '2026-10-19');
        $arrived = $this->row(true, schedule: $night, date: '2026-10-19');
        $this->travelTo(CarbonImmutable::parse('2026-10-20 01:59', 'Asia/Jakarta'));
        $this->assertFalse($absent->isExpiredReservation());
        foreach (['kasir.dashboard', 'kasir.antrean.index'] as $route) {
            $dom = new \DOMDocument;
            @$dom->loadHTML($this->get(route($route))->assertOk()->getContent());
            $trigger = (new \DOMXPath($dom))->query('//button[@data-open-attendance-modal and @data-registration-id="'.$absent->id_registrasi.'"]')->item(0);
            $this->assertNotNull($trigger);
            $this->assertStringContainsString('(+1 hari)', $trigger->getAttribute('data-session'));
        }
        $html = $this->get(route('kasir.antrean.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Tandai Hadir', $this->rowHtml($html, $absent));
        $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'Asia/Jakarta'));
        $this->assertTrue($absent->isExpiredReservation());
        $before = $this->clinicalState();
        $response = $this->get(route('kasir.antrean.index'))->assertOk();
        foreach ([$absent, $arrived] as $registration) {
            $this->assertNotContains($registration->id_registrasi, $response->viewData('reservations')->modelKeys());
            $response->assertDontSee('data-registration-id="'.$registration->id_registrasi.'"', false);
        }
        $this->post(route('kasir.pendaftaran.registration.call', $arrived))
            ->assertSessionHasErrors(['registration' => 'Sesi praktik sudah selesai.']);
        $this->assertSame($before, $this->clinicalState());
    }

    public function test_examination_started_at_inclusive_start_can_continue_after_overnight_end(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-19 21:59', 'Asia/Jakarta'));
        $night = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 1, 'start_time' => '22:00', 'end_time' => '02:00']);
        $registration = $this->row(schedule: $night, date: '2026-10-19');
        $this->assertFalse($registration->isInOpenSession());
        $this->travelTo(CarbonImmutable::parse('2026-10-19 22:00', 'Asia/Jakarta'));
        $queue = app(VisitRegistrationQueueService::class);
        $registration = $queue->checkIn($registration);
        $queue->call($registration);
        $rme = app(RmeService::class)->claim($registration->rme, $this->doctor);
        $this->assertSame(Rme::STATUS_CLAIMED, $rme->status_rme);
        $this->assertSame('in_service', $registration->fresh()->queue_status);
        $before = $this->clinicalState();

        $this->travelTo(CarbonImmutable::parse('2026-10-20 02:00', 'Asia/Jakarta'));
        $response = $this->get(route('kasir.antrean.index'))->assertOk();
        $this->assertContains($registration->id_registrasi, $response->viewData('reservations')->modelKeys());
        $this->assertSame(1, (int) $response->viewData('queueKpis')->examining);
        $this->assertSame(0, (int) $response->viewData('queueKpis')->waiting);
        $this->assertSame('continue', app(RmeService::class)->examinationAction($rme->fresh(), $this->doctor));
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.dashboard'))->assertOk()->assertSee('Lanjutkan Pemeriksaan');
        $this->get(route('dokter.ui.rme.show', $rme))->assertOk();
        $this->assertSame($before, $this->clinicalState());
    }

    private function clinicalState(): array
    {
        return [
            VisitRegistration::orderBy('id_registrasi')->get()->toArray(),
            Rme::orderBy('id_rme')->get()->toArray(),
        ];
    }

    public function test_attention_orders_action_priority_then_registration_creation_not_rme_creation(): void
    {
        $late = $this->row(true);
        $early = $this->row(true, $this->doctor('DKT002'));
        $skipped = $this->row(true, $this->doctor('DKT003'));
        $checkin = $this->row(false, $this->doctor('DKT004'));
        $ordinary = $this->row(true);
        $late->forceFill(['created_at' => '2026-10-20 09:00:00'])->save();
        $early->forceFill(['created_at' => '2026-10-20 08:00:00'])->save();
        $early->rme->forceFill(['created_at' => '2026-10-20 11:00:00'])->save();
        $late->rme->forceFill(['created_at' => '2026-10-20 07:00:00'])->save();
        $skipped->forceFill(['queue_status' => 'skipped', 'created_at' => '2026-10-20 06:00:00'])->save();
        $checkin->forceFill(['created_at' => '2026-10-20 05:00:00'])->save();
        $ordinary->forceFill(['created_at' => '2026-10-20 01:00:00'])->save();
        $response = $this->get(route('kasir.dashboard'))->assertOk();
        $this->assertSame([$early->id_registrasi, $late->id_registrasi, $skipped->id_registrasi, $checkin->id_registrasi], $response->viewData('attentionRows')->pluck('id_registrasi')->all());
        $this->assertSame(4, $response->viewData('attentionCount'));
    }

    public function test_only_cashier_can_access_operational_queue(): void
    {
        $this->get(route('kasir.antrean.index'))->assertOk();
        foreach (['admin', 'dokter', 'apoteker'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']))->get(route('kasir.antrean.index'))->assertForbidden();
        }
        auth()->logout();
        $this->get(route('kasir.antrean.index'))->assertRedirect(route('login'));
    }
}
