<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\VisitRegistrationQueueService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class QueueLifecycleIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private User $cashier;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-24 10:00:00', 'Asia/Jakarta'));
        $this->doctor = Dokter::create([
            'id_dokter' => 'DKT-R5',
            'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id,
            'spesialisasi' => 'umum',
        ]);
        $this->cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
    }

    public function test_doctor_queue_excludes_stale_states_but_keeps_history_and_today_queue_count_current(): void
    {
        $oldWaiting = $this->registration('2026-10-20', VisitRegistration::QUEUE_WAITING);
        $oldSkipped = $this->registration('2026-10-20', VisitRegistration::QUEUE_SKIPPED);
        $oldCalled = $this->registration('2026-10-20', VisitRegistration::QUEUE_CALLED);
        $oldAbsent = $this->registration('2026-10-20', VisitRegistration::QUEUE_WAITING, false);
        $today = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING);
        $expiredToday = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, true, '07:00', '09:00');

        $response = $this->actingAs($this->doctor->user)
            ->get(route('dokter.ui.antrian.index'))
            ->assertOk()
            ->assertSee($today->id_rme)
            ->assertDontSee($oldWaiting->id_rme)
            ->assertDontSee($oldSkipped->id_rme)
            ->assertDontSee($oldCalled->id_rme)
            ->assertDontSee($oldAbsent->id_rme)
            ->assertDontSee($expiredToday->id_rme);

        $this->assertSame([$today->id_rme], $response->viewData('rmes')->pluck('id_rme')->all());
        $this->assertDatabaseCount('visit_registrations', 6);
        $this->actingAs($this->doctor->user)
            ->get(route('dokter.ui.dashboard'))
            ->assertOk()
            ->assertViewHas('todayQueueCount', 1);
    }

    public function test_legacy_fallback_does_not_put_unlinked_drafts_in_active_queue(): void
    {
        $patient = $this->patient();
        $old = Rme::create([
            'id_rme' => 'RME-LEGACY-OLD',
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => '2026-10-20',
            'status_rme' => Rme::STATUS_DRAFT,
        ]);
        $today = Rme::create([
            'id_rme' => 'RME-LEGACY-TODAY',
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => '2026-10-24',
            'status_rme' => Rme::STATUS_DRAFT,
        ]);

        $this->actingAs($this->doctor->user)
            ->get(route('dokter.ui.antrian.index'))
            ->assertOk()
            ->assertDontSee($today->id_rme)
            ->assertDontSee($old->id_rme);
        $this->assertDatabaseHas('rmes', ['id_rme' => $old->id_rme]);
        $this->assertDatabaseHas('rmes', ['id_rme' => $today->id_rme]);
    }

    public function test_valid_overnight_session_is_visible_after_midnight(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-24 01:00:00', 'Asia/Jakarta'));
        $overnight = $this->registration('2026-10-23', VisitRegistration::QUEUE_WAITING, true, '22:00', '02:00', true);

        $this->actingAs($this->doctor->user)
            ->get(route('dokter.ui.antrian.index'))
            ->assertOk()
            ->assertSee($overnight->id_rme);
    }

    public function test_historical_in_service_is_preserved_as_active_clinical_work_but_not_counted_as_today_queue(): void
    {
        $old = $this->registration('2026-10-20', VisitRegistration::QUEUE_IN_SERVICE);
        $old->rme->update(['status_rme' => Rme::STATUS_CLAIMED]);

        $response = $this->actingAs($this->doctor->user)->get(route('dokter.ui.dashboard'))->assertOk();

        $this->assertTrue($response->viewData('queueItems')->contains('id_registrasi', $old->id_registrasi));
        $this->assertSame(0, $response->viewData('todayQueueCount'));
        $this->assertDatabaseHas('visit_registrations', [
            'id_registrasi' => $old->id_registrasi,
            'queue_status' => VisitRegistration::QUEUE_IN_SERVICE,
        ]);
    }

    public function test_requeue_places_skipped_patient_after_active_head_and_before_remaining_waiters(): void
    {
        $skipped = $this->registration('2026-10-24', VisitRegistration::QUEUE_SKIPPED, true, '09:00', '12:00', false, 1, '09:00');
        $active = $this->registration('2026-10-24', VisitRegistration::QUEUE_CALLED, true, '09:00', '12:00', false, 2, '09:01');
        $next = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, true, '09:00', '12:00', false, 3, '09:02');
        $tail = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, true, '09:00', '12:00', false, 4, '09:03');
        $absent = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, false, '09:00', '12:00', false, 5, '08:30');
        $originalNumber = $skipped->queue_number;

        app(VisitRegistrationQueueService::class)->requeue($skipped);

        $ordered = VisitRegistration::whereIn('id_registrasi', [$active->id_registrasi, $skipped->id_registrasi, $next->id_registrasi, $tail->id_registrasi])
            ->orderByRaw('COALESCE(queue_positioned_at, reserved_at, checked_in_at, created_at)')
            ->orderBy('queue_number')
            ->pluck('id_registrasi')
            ->all();
        $this->assertSame([$active->id_registrasi, $skipped->id_registrasi, $next->id_registrasi, $tail->id_registrasi], $ordered);
        $this->assertSame($originalNumber, $skipped->refresh()->queue_number);
        $this->assertSame('08:30', $absent->refresh()->queue_positioned_at->format('H:i'));

        $active->update(['queue_status' => VisitRegistration::QUEUE_COMPLETED]);
        try {
            app(VisitRegistrationQueueService::class)->call($next);
            $this->fail('A crafted call must still follow the requeued session head.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('registration', $e->errors());
        }
        app(VisitRegistrationQueueService::class)->call($skipped->refresh());
        $this->assertSame(VisitRegistration::QUEUE_CALLED, $skipped->refresh()->queue_status);
    }

    public function test_requeue_without_active_call_gives_exactly_one_waiting_turn_penalty(): void
    {
        $skipped = $this->registration('2026-10-24', VisitRegistration::QUEUE_SKIPPED, true, '09:00', '12:00', false, 1, '09:00');
        $head = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, true, '09:00', '12:00', false, 2, '09:01');
        $next = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, true, '09:00', '12:00', false, 3, '09:02');
        $tail = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, true, '09:00', '12:00', false, 4, '09:03');

        app(VisitRegistrationQueueService::class)->requeue($skipped);

        $ordered = VisitRegistration::where('attendance_status', VisitRegistration::ATTENDANCE_ARRIVED)
            ->where('queue_status', VisitRegistration::QUEUE_WAITING)
            ->orderBy('queue_positioned_at')->orderBy('queue_number')
            ->pluck('id_registrasi')->all();
        $this->assertSame([$head->id_registrasi, $skipped->id_registrasi, $next->id_registrasi, $tail->id_registrasi], $ordered);
    }

    public function test_only_not_arrived_reservation_can_be_cancelled_and_ui_uses_same_rule(): void
    {
        $eligible = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, false);
        $eligible->update(['id_rme' => null]);
        $walkIn = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING, false, source: VisitRegistration::SOURCE_WALK_IN);
        $arrived = $this->registration('2026-10-24', VisitRegistration::QUEUE_WAITING);

        $html = $this->actingAs($this->cashier)->get(route('kasir.antrean.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-registration-id="'.$eligible->id_registrasi.'"', $html);
        $this->assertStringContainsString('data-cancel-url="'.route('kasir.pendaftaran.registration.cancel', $eligible).'"', $html);
        $this->assertStringNotContainsString('data-cancel-url="'.route('kasir.pendaftaran.registration.cancel', $walkIn).'"', $html);
        $this->assertStringNotContainsString('data-cancel-url="'.route('kasir.pendaftaran.cancel', $arrived->rme).'"', $html);

        $this->post(route('kasir.pendaftaran.registration.cancel', $eligible))
            ->assertRedirect(route('kasir.pendaftaran.index'))
            ->assertSessionHasNoErrors();
        $this->assertSame(VisitRegistration::QUEUE_CANCELLED, $eligible->refresh()->queue_status);

        foreach ([$walkIn, $arrived] as $protected) {
            $this->post(route('kasir.pendaftaran.registration.cancel', $protected))
                ->assertRedirect()
                ->assertSessionHasErrors('registration');
            $this->assertNotSame(VisitRegistration::QUEUE_CANCELLED, $protected->refresh()->queue_status);
        }
    }

    public function test_crafted_cancellation_rejects_all_started_or_closed_states_without_deleting_history(): void
    {
        $protected = collect();
        foreach ([
            VisitRegistration::QUEUE_CALLED,
            VisitRegistration::QUEUE_SKIPPED,
            VisitRegistration::QUEUE_IN_SERVICE,
            VisitRegistration::QUEUE_COMPLETED,
        ] as $status) {
            $registration = $this->registration('2026-10-24', $status, true);
            if ($status === VisitRegistration::QUEUE_IN_SERVICE) {
                $registration->rme->update(['status_rme' => Rme::STATUS_CLAIMED]);
            }

            $this->actingAs($this->cashier)
                ->post(route('kasir.pendaftaran.registration.cancel', $registration))
                ->assertRedirect()
                ->assertSessionHasErrors('registration');

            $this->assertSame($status, $registration->refresh()->queue_status);
            $this->assertDatabaseHas('rmes', ['id_rme' => $registration->id_rme]);
            $protected->push($registration);
        }

        $html = $this->actingAs($this->cashier)->get(route('kasir.antrean.index'))->assertOk()->getContent();
        foreach ($protected as $registration) {
            $this->assertStringNotContainsString('data-cancel-url="'.route('kasir.pendaftaran.cancel', $registration->rme).'"', $html);
        }
    }

    private function registration(
        string $date,
        string $status,
        bool $arrived = true,
        string $start = '09:00',
        string $end = '12:00',
        bool $overnight = false,
        ?int $number = null,
        ?string $position = null,
        string $source = VisitRegistration::SOURCE_RESERVATION,
    ): VisitRegistration {
        $number ??= ++$this->sequence;
        $id = 'R5-'.str_pad((string) ++$this->sequence, 3, '0', STR_PAD_LEFT);
        $patient = $this->patient($id);
        $rme = Rme::create([
            'id_rme' => 'RME-'.$id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => $date,
            'status_rme' => Rme::STATUS_DRAFT,
        ]);
        $endDate = $overnight ? CarbonImmutable::parse($date)->addDay()->toDateString() : $date;

        return VisitRegistration::create([
            'id_registrasi' => $id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter,
            'id_rme' => $rme->id_rme,
            'service_date' => $date,
            'session_start_at' => $date.' '.$start,
            'session_end_at' => $endDate.' '.$end,
            'queue_number' => $number,
            'source' => $source,
            'attendance_status' => $arrived ? VisitRegistration::ATTENDANCE_ARRIVED : VisitRegistration::ATTENDANCE_NOT_ARRIVED,
            'queue_status' => $status,
            'queue_positioned_at' => $date.' '.($position ?? $start),
            'reserved_at' => $date.' '.$start,
            'checked_in_at' => $arrived ? $date.' '.$start : null,
        ])->refresh();
    }

    private function patient(?string $id = null): Pasien
    {
        $id ??= 'PAT-'.++$this->sequence;

        return Pasien::create([
            'id_pasien' => $id,
            'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Pasien '.$id,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
    }
}
