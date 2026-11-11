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
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QueueSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private DoctorPracticeSchedule $morning;

    private DoctorPracticeSchedule $afternoon;

    private User $cashier;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 09:30', 'Asia/Jakarta'));
        $this->cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $this->doctor = Dokter::create(['id_dokter' => 'DKT001', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $schedules = app(DoctorScheduleService::class);
        $this->morning = $schedules->save($this->doctor, ['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
        $this->afternoon = $schedules->save($this->doctor, ['weekday' => 2, 'start_time' => '14:00', 'end_time' => '17:00']);
    }

    public function test_absent_reservation_does_not_block_arrived_head_and_is_not_mutated(): void
    {
        $absent = $this->row(arrived: false);
        $original = $absent->getAttributes();
        $arrived = $this->row();
        $html = $this->page();
        $this->assertSame([$arrived->id_registrasi], $this->visibleCalls($html));
        $this->actingAs($this->cashier)->post(route('kasir.pendaftaran.registration.call', $arrived))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(VisitRegistration::QUEUE_CALLED, $arrived->refresh()->queue_status);
        $this->assertSame($original, $absent->refresh()->getAttributes());
        $this->assertSame(1, $absent->queue_number);
        $this->assertSame(2, $arrived->queue_number);
    }

    public function test_only_arrived_head_has_a_call_button_and_forged_non_head_request_is_rejected(): void
    {
        $first = $this->row();
        $second = $this->row();
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $html = $this->page();
        $this->assertSame([$first->id_registrasi], $this->visibleCalls($html));
        $this->assertStringContainsString('D01A002', $html);
        $this->assertStringContainsString('Hadir • Menunggu', $html);
        $this->assertStringNotContainsString('Waktu Masuk', $html);
        $this->actingAs($this->cashier)->post(route('kasir.pendaftaran.registration.call', $second))->assertSessionHasErrors('registration');
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
        // Even if the visible subset omits the real head, the second row is not promoted.
        $this->assertNotContains($second->id_registrasi, app(VisitRegistrationQueueService::class)->callableRegistrationIds([$second]));
    }

    public static function busyCases(): array
    {
        return [['called', false], ['called', true], ['in_service', false], ['in_service', true]];
    }

    #[DataProvider('busyCases')]
    public function test_busy_doctor_blocks_calls_and_hides_buttons_across_sessions(string $status, bool $crossSession): void
    {
        $first = $this->row();
        $next = $this->row($crossSession ? $this->afternoon : $this->morning);
        if ($status === 'called') {
            app(VisitRegistrationQueueService::class)->call($first);
        } else {
            app(VisitRegistrationQueueService::class)->call($first);
            app(RmeService::class)->claim($first->rme, $this->doctor);
        }
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $html = $this->page();
        $this->assertSame([], $this->visibleCalls($html));
        $this->assertStringContainsString($crossSession ? 'D01B001' : 'D01A002', $html);
        $this->actingAs($this->cashier)->post(route('kasir.pendaftaran.registration.call', $next))->assertSessionHasErrors('registration');
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
    }

    public function test_skip_releases_doctor_without_renumbering_or_repositioning_waiting_rows(): void
    {
        $first = $this->row();
        $next = $this->row();
        $position = $next->queue_positioned_at;
        $queue = app(VisitRegistrationQueueService::class);
        $queue->call($first);
        $queue->skip($first);
        $this->assertSame([$next->id_registrasi], $this->visibleCalls($this->page()));
        $queue->call($next);
        $this->assertSame(VisitRegistration::QUEUE_SKIPPED, $first->refresh()->queue_status);
        $this->assertSame(VisitRegistration::QUEUE_CALLED, $next->refresh()->queue_status);
        $this->assertTrue($position->equalTo($next->queue_positioned_at));
        $this->assertSame(2, $next->queue_number);
    }

    public static function laterCalls(): array
    {
        return [['reservation', false], ['walk_in', false], ['reservation', true], ['walk_in', true]];
    }

    #[DataProvider('laterCalls')]
    public function test_expired_call_does_not_hide_or_reject_a_new_session_head(string $source, bool $previousDate): void
    {
        $first = $this->row();
        app(VisitRegistrationQueueService::class)->call($first);
        $original = $first->refresh()->getAttributes();
        $date = $previousDate ? '2026-10-27' : '2026-10-20';
        $schedule = $previousDate ? $this->morning : $this->afternoon;
        $this->travelTo(CarbonImmutable::parse($date.' '.$schedule->start_time, 'Asia/Jakarta')->addMinutes(30));
        $patient = Pasien::create(['id_pasien' => 'NEW-HEAD', 'no_rm' => 'NEW-HEAD', 'nama_pasien' => 'Pasien berikutnya', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        if ($source === 'walk_in') {
            $rme = app(\App\Services\VisitRegistrationService::class)->register($this->cashier, $patient->id_pasien, $this->doctor->id_dokter);
            $next = $rme->visitRegistration;
        } else {
            $next = app(VisitRegistrationRecordService::class)->create($patient, $this->doctor, $schedule, $date);
            app(VisitRegistrationQueueService::class)->checkIn($next);
        }
        $identity = [$next->id_registrasi, $next->queue_number, (string) $next->queue_positioned_at];
        $this->assertSame([$next->id_registrasi], $this->visibleCalls($this->page()));
        $url = route('kasir.pendaftaran.registration.call', $next);
        $this->post($url)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('called', $next->refresh()->queue_status);
        $this->assertSame($identity, [$next->id_registrasi, $next->queue_number, (string) $next->queue_positioned_at]);
        $calledAt = (string) $next->called_at;
        $this->post($url)->assertSessionHasErrors('registration');
        $this->assertSame($calledAt, (string) $next->refresh()->called_at);
        app(RmeService::class)->claim($next->rme, $this->doctor);
        $this->assertSame('in_service', $next->refresh()->queue_status);
        $this->assertSame(Rme::STATUS_CLAIMED, $next->rme->fresh()->status_rme);
        $this->assertSame($original, $first->refresh()->getAttributes());
    }

    public function test_expired_unfinished_examination_still_blocks_a_later_session(): void
    {
        $first = $this->row();
        app(VisitRegistrationQueueService::class)->call($first);
        app(RmeService::class)->claim($first->rme, $this->doctor);
        $next = $this->row($this->afternoon);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 14:30', 'Asia/Jakarta'));
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $this->assertSame([], $this->visibleCalls($this->page()));
        $this->post(route('kasir.pendaftaran.registration.call', $next))->assertSessionHasErrors('registration');
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
    }

    public static function actionStates(): array
    {
        return [['waiting', 'call'], ['called', 'skip'], ['skipped', 'requeue'], ['in_service', null], ['completed', null]];
    }

    #[DataProvider('actionStates')]
    public function test_cashier_actions_match_queue_state_and_closed_states_reject_posts(string $state, ?string $action): void
    {
        $row = $this->row();
        $queue = app(VisitRegistrationQueueService::class);
        if (in_array($state, ['called', 'skipped', 'in_service'], true)) {
            $queue->call($row);
        }
        if ($state === 'skipped') {
            $queue->skip($row);
        } elseif ($state === 'in_service') {
            app(RmeService::class)->claim($row->rme, $this->doctor);
        } elseif ($state === 'completed') {
            $row->update(['queue_status' => 'completed']); // Isolated completed-state fixture.
        }
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $dom = new \DOMDocument;
        @$dom->loadHTML($this->page());
        $xpath = new \DOMXPath($dom);
        foreach (['call', 'skip', 'requeue'] as $candidate) {
            $url = route('kasir.pendaftaran.registration.'.$candidate, $row);
            $this->assertSame($candidate === $action ? 1 : 0, $xpath->query('//form[@data-queue-action and @action="'.$url.'"]')->length);
        }
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
        if ($action !== null) {
            $this->post(route('kasir.pendaftaran.registration.'.$action, $row))->assertSessionHasNoErrors();
            $this->assertSame(match ($action) {'call' => 'called', 'skip' => 'skipped', 'requeue' => 'waiting'}, $row->refresh()->queue_status);
        } else {
            foreach (['call', 'skip', 'requeue'] as $candidate) {
                $this->post(route('kasir.pendaftaran.registration.'.$candidate, $row))->assertSessionHasErrors('registration');
                $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
            }
        }
    }

    public static function forbiddenRoles(): array
    {
        return [['admin'], ['dokter'], ['apoteker']];
    }

    #[DataProvider('forbiddenRoles')]
    public function test_non_cashier_roles_cannot_use_the_cashier_queue_or_call_endpoint(string $role): void
    {
        $row = $this->row();
        $before = $row->getAttributes();
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']));
        $this->get(route('kasir.antrean.index'))->assertForbidden();
        $this->post(route('kasir.pendaftaran.registration.call', $row))->assertForbidden();
        $this->assertSame($before, $row->refresh()->getAttributes());
    }

    public function test_called_claim_blocks_second_examination_and_normal_finalization_releases_next_call(): void
    {
        $first = $this->row();
        $next = $this->row($this->afternoon);
        $service = app(RmeService::class);
        app(VisitRegistrationQueueService::class)->call($first);
        $service->claim($first->rme, $this->doctor);
        $this->actingAs($this->doctor->user)->post(route('dokter.ui.rme.claim', $next->rme))->assertSessionHasErrors('claim');
        $this->assertSame(Rme::STATUS_DRAFT, $next->rme->refresh()->status_rme);
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $next->refresh()->queue_status);
        $service->claim($first->rme->refresh(), $this->doctor); // Existing claim remains idempotent.
        $first->rme->update(['keluhan' => 'Keluhan', 'diagnosis' => 'Diagnosis']);
        $service->finalize($first->rme->refresh(), $this->doctor);
        $this->assertSame(VisitRegistration::QUEUE_COMPLETED, $first->refresh()->queue_status);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 14:30', 'Asia/Jakarta'));
        $this->assertSame([$next->id_registrasi], $this->visibleCalls($this->page()));
        app(VisitRegistrationQueueService::class)->call($next);
        $service->claim($next->rme, $this->doctor);
        $this->assertSame(1, VisitRegistration::where('id_dokter', $this->doctor->id_dokter)->where('queue_status', VisitRegistration::QUEUE_IN_SERVICE)->count());
        $this->assertSame(1, Rme::where('id_dokter', $this->doctor->id_dokter)->where('status_rme', Rme::STATUS_CLAIMED)->count());
    }

    public function test_legacy_claimed_rme_without_registration_also_prevents_new_work(): void
    {
        $next = $this->row();
        Rme::create(['id_rme' => 'LEGACY-BUSY', 'id_pasien' => $next->id_pasien, 'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => '2026-10-20', 'status_rme' => Rme::STATUS_CLAIMED]);
        $this->assertSame([], $this->visibleCalls($this->page()));
        $this->actingAs($this->cashier)->post(route('kasir.pendaftaran.registration.call', $next))->assertSessionHasErrors('registration');
        $this->actingAs($this->doctor->user)->post(route('dokter.ui.rme.claim', $next->rme))->assertSessionHasErrors('claim');
        $this->assertSame(VisitRegistration::QUEUE_WAITING, $next->refresh()->queue_status);
    }

    public function test_a_busy_doctor_does_not_block_another_doctors_queue_or_examination(): void
    {
        $first = $this->row();
        app(VisitRegistrationQueueService::class)->call($first);
        app(RmeService::class)->claim($first->rme, $this->doctor);
        $other = Dokter::create(['id_dokter' => 'DKT002', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $schedule = app(DoctorScheduleService::class)->save($other, ['weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00']);
        $patient = Pasien::create(['id_pasien' => 'OTHER', 'no_rm' => 'OTHER', 'nama_pasien' => 'Other', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $row = app(VisitRegistrationRecordService::class)->create($patient, $other, $schedule, '2026-10-20');
        app(VisitRegistrationQueueService::class)->checkIn($row);
        $row->refresh();
        $this->assertSame([$row->id_registrasi], $this->visibleCalls($this->page()));
        app(VisitRegistrationQueueService::class)->call($row);
        app(RmeService::class)->claim($row->rme, $other);
        $this->assertSame(VisitRegistration::QUEUE_IN_SERVICE, $row->refresh()->queue_status);
        $this->assertSame(VisitRegistration::QUEUE_IN_SERVICE, $first->refresh()->queue_status);
    }

    private function row(?DoctorPracticeSchedule $schedule = null, bool $arrived = true): VisitRegistration
    {
        $schedule ??= $this->morning;
        $clock = CarbonImmutable::now();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 '.$schedule->start_time, 'Asia/Jakarta')->addMinutes(30));
        $id = 'SAFE-'.++$this->sequence;
        $patient = Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $row = app(VisitRegistrationRecordService::class)->create($patient, $this->doctor, $schedule, '2026-10-20');
        if ($arrived) {
            app(VisitRegistrationQueueService::class)->checkIn($row);
        }
        $this->travelTo($clock);

        return $row->refresh();
    }

    private function page(): string
    {
        return $this->actingAs($this->cashier)->get(route('kasir.antrean.index'))->assertOk()->getContent();
    }

    private function visibleCalls(string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $ids = [];
        foreach ($xpath->query('//tr[@data-registration-id]//form[contains(@action,"/panggil")]') as $form) {
            $this->assertSame(0, $xpath->query('.//button[@disabled]', $form)->length);
            $ids[] = $form->parentNode->parentNode->parentNode->getAttribute('data-registration-id');
        }

        return $ids;
    }
}
