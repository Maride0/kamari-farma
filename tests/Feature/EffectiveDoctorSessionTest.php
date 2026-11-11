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
use App\Services\VisitRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EffectiveDoctorSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->at('08:45');
    }

    public static function conflictBoundaries(): array
    {
        return array_map(fn ($time) => [$time], ['08:00', '12:19', '13:00', '16:00', '20:00']);
    }

    #[DataProvider('conflictBoundaries')]
    public function test_raka_conflict_never_advertises_or_accepts_an_eligible_session(string $time): void
    {
        [$doctor, $first, $second, $reservation] = $this->rakaConflict();
        $before = $reservation->getAttributes();
        $this->at($time);
        $schedules = app(DoctorScheduleService::class);
        $rows = $schedules->today($doctor);
        $this->assertCount(2, $rows);
        $this->assertSame(['13:00', '13:00'], array_map(fn ($row) => $row['start']->format('H:i'), $rows));
        $this->assertSame(['16:00', '20:00'], array_map(fn ($row) => $row['end']->format('H:i'), $rows));
        $this->assertSame([false, false], array_column($rows, 'on_duty'));
        $this->assertNull($schedules->currentInterval($doctor));
        $this->assertSame([], $schedules->sessionsForDate($doctor, '2026-10-26'));

        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $patient = $this->patient('NEW');
        $page = $this->actingAs($cashier)->get(route('kasir.pendaftaran.index'))
            ->assertOk()->assertSee('13:00–16:00')->assertSee('Konflik sesi tersimpan');
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $xpath = new \DOMXPath($dom);
        $todayText = $xpath->query('//section[@aria-labelledby="today-schedules"]')->item(0)->textContent;
        $this->assertStringNotContainsString('08:00–13:00', $todayText);
        $this->assertStringNotContainsString('Sedang Praktik', $todayText);
        $this->assertSame(0, $xpath->query('//select[@id="registration-doctor"]/option[@value="DKT002"]')->length);
        $this->getJson(route('kasir.pendaftaran.sessions', ['id_dokter' => $doctor->id_dokter, 'service_date' => '2026-10-26']))
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('message', DoctorScheduleService::CONFLICT_MESSAGE);
        $this->post(route('kasir.pendaftaran.store'), ['id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter])
            ->assertSessionHasErrors('id_dokter');
        foreach ([$first, $second] as $schedule) {
            $this->post(route('kasir.pendaftaran.reservasi.store'), [
                'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
                'doctor_practice_schedule_id' => $schedule->id, 'service_date' => '2026-10-26',
            ])->assertSessionHasErrors('doctor_practice_schedule_id');
        }
        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertDatabaseCount('visit_registrations', 1);
        $this->assertDatabaseCount('rmes', 0);
    }

    public function test_operator_can_resolve_recurrence_overlap_without_transferring_or_rewriting_the_reservation(): void
    {
        [$doctor, $first, $second, $reservation] = $this->rakaConflict();
        $before = $reservation->getAttributes();
        $this->edit($doctor, $second, 1, '16:00', '20:00');
        $this->at('12:19');
        $doctor->refresh();
        $this->assertNull(app(DoctorScheduleService::class)->currentInterval($doctor));
        $this->assertSame('Belum Praktik', app(DoctorScheduleService::class)->today($doctor)[0]['status']);
        $this->assertSame([$first->id, $second->id], array_column(app(DoctorScheduleService::class)->sessionsForDate($doctor, '2026-10-26'), 'schedule_id'));
        $this->at('13:00');
        $this->assertSame($first->id, app(DoctorScheduleService::class)->currentInterval($doctor)['schedule_id']);
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $rme = app(VisitRegistrationService::class)->register($cashier, $this->patient('P2')->id_pasien, $doctor->id_dokter);
        $this->assertSame($first->id, $rme->visitRegistration->doctor_practice_schedule_id);
        $this->assertSame('13:00', $rme->visitRegistration->session_start_at->format('H:i'));
        $this->at('16:00');
        $rme = app(VisitRegistrationService::class)->register($cashier, $this->patient('P3')->id_pasien, $doctor->id_dokter);
        $this->assertSame($second->id, $rme->visitRegistration->doctor_practice_schedule_id);
        $this->assertSame('16:00', $rme->visitRegistration->session_start_at->format('H:i'));
        $this->at('20:00');
        $this->assertNull(app(DoctorScheduleService::class)->currentInterval($doctor));
        $this->assertSame($before, $reservation->refresh()->getAttributes());
    }

    public function test_unsafe_edit_and_new_session_are_rejected_against_a_preserved_occurrence(): void
    {
        [$doctor, $first, $second, $reservation] = $this->rakaConflict();
        $this->edit($doctor, $second, 1, '16:00', '20:00');
        $before = $reservation->getAttributes();
        $this->assertValidation(fn () => $this->edit($doctor, $second, 1, '13:00', '20:00'), 'Konflik sesi');
        $this->assertSame('16:00', substr($second->refresh()->start_time, 0, 5));
        // Recurring #22 ends at 13:00, but its dated occurrence ends at 16:00.
        $this->assertValidation(fn () => app(DoctorScheduleService::class)->save($doctor, [
            'weekday' => 1, 'start_time' => '14:00', 'end_time' => '15:00',
        ]), 'Konflik sesi');
        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertDatabaseCount('doctor_practice_schedules', 2);
    }

    public function test_safe_edit_preserves_occurrence_and_unreserved_dates_use_new_recurrence(): void
    {
        $doctor = $this->doctor();
        $first = $this->schedule($doctor, 1, '13:00', '16:00');
        $reservation = $this->reserve($doctor, $first);
        $before = $reservation->getAttributes();
        $this->edit($doctor, $first, 1, '08:00', '13:00');
        $doctor->refresh();
        $this->assertSame('13:00', app(DoctorScheduleService::class)->sessionForSchedule($doctor, $first->id, '2026-10-26')['start']->format('H:i'));
        $this->assertSame('08:00', app(DoctorScheduleService::class)->sessionForSchedule($doctor, $first->id, '2026-11-02')['start']->format('H:i'));
        $this->assertSame($before, $reservation->refresh()->getAttributes());
    }

    public function test_overnight_preservation_checks_the_next_calendar_day_and_allows_adjacency(): void
    {
        $doctor = $this->doctor();
        $night = $this->schedule($doctor, 1, '22:00', '02:00');
        $reservation = $this->reserve($doctor, $night);
        $this->edit($doctor, $night, 1, '22:00', '23:00');
        $this->assertValidation(fn () => app(DoctorScheduleService::class)->save($doctor, [
            'weekday' => 2, 'start_time' => '01:00', 'end_time' => '03:00',
        ]), 'Konflik sesi');
        $next = $this->schedule($doctor, 2, '02:00', '04:00');
        $this->at('2026-10-27 01:59');
        $doctor->refresh();
        $current = app(DoctorScheduleService::class)->currentInterval($doctor);
        $this->assertSame($night->id, $current['schedule_id']);
        $this->assertSame('2026-10-26', $current['service_date']);
        $this->assertNull(app(DoctorScheduleService::class)->registrationSessionError($reservation));
        $this->at('2026-10-27 02:00');
        $this->assertSame($next->id, app(DoctorScheduleService::class)->currentInterval($doctor)['schedule_id']);
        $this->assertSame('Sesi praktik sudah selesai.', app(DoctorScheduleService::class)->registrationSessionError($reservation));
    }

    public function test_next_day_preserved_occurrence_is_included_in_overnight_conflict_and_batched_reads(): void
    {
        $doctor = $this->doctor();
        $night = $this->schedule($doctor, 1, '22:00', '01:00');
        $next = $this->schedule($doctor, 2, '01:00', '04:00');
        $tomorrow = app(VisitRegistrationRecordService::class)->create(
            $this->patient('TOMORROW'), $doctor, $next, '2026-10-27',
        );
        $tonight = $this->reserve($doctor, $night);
        // Legacy edits make the effective sessions overlap across midnight.
        $next->update(['start_time' => '02:00']);
        $tonight->update(['session_end_at' => '2026-10-27 02:00:00']);
        $this->at('23:00');
        $service = app(DoctorScheduleService::class);
        $unbatched = $service->today($doctor->refresh());
        $this->assertTrue($unbatched[0]['conflict']);
        $this->assertFalse($unbatched[0]['on_duty']);
        $service->primeRegistrationSessions([$tonight, $tomorrow]);
        $this->assertEquals($unbatched, $service->today($tonight->dokter));
        $this->assertNull($service->currentInterval($tonight->dokter));
        $this->assertValidation(fn () => $this->edit($doctor, $night, 1, '22:00', '01:00'), 'Konflik sesi');
    }

    public function test_different_snapshots_for_one_identity_block_every_affected_session(): void
    {
        $doctor = $this->doctor();
        $first = $this->schedule($doctor, 1, '08:00', '13:00');
        $second = $this->schedule($doctor, 1, '13:00', '20:00');
        $reservation = $this->reserve($doctor, $first);
        $other = app(VisitRegistrationRecordService::class)->create($this->patient('OTHER'), $doctor, $first, '2026-10-26');
        $other->update(['session_end_at' => '2026-10-26 16:00:00']);
        $before = $reservation->getAttributes();
        $this->at('13:00');
        $rows = app(DoctorScheduleService::class)->today($doctor->refresh());
        $this->assertSame([true, true], array_column($rows, 'conflict'));
        $this->assertNull(app(DoctorScheduleService::class)->currentInterval($doctor));
        $this->assertSame($before, $reservation->refresh()->getAttributes());
    }

    public function test_queue_check_in_call_requeue_and_examination_start_are_blocked_by_the_same_conflict(): void
    {
        [$doctor, , , $reservation] = $this->rakaConflict();
        $this->at('13:00');
        $queue = app(VisitRegistrationQueueService::class);
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $this->actingAs($cashier);
        foreach (['kasir.dashboard', 'kasir.antrean.index'] as $route) {
            $page = $this->get(route($route))->assertOk();
            $this->assertStringNotContainsString('data-check-in-url="'.route('kasir.pendaftaran.registration.check-in', $reservation).'"', $page->getContent());
        }
        $before = $reservation->getAttributes();
        $this->assertValidation(fn () => $queue->checkIn($reservation), 'Konflik sesi');
        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertDatabaseCount('rmes', 0);
        $reservation->update(['attendance_status' => VisitRegistration::ATTENDANCE_ARRIVED]);
        $this->assertFalse($reservation->isInOpenSession());
        $this->assertSame([], $queue->callableRegistrationIds([$reservation]));
        $this->assertValidation(fn () => $queue->call($reservation), 'Konflik sesi');
        $reservation->update(['queue_status' => VisitRegistration::QUEUE_SKIPPED]);
        $this->assertValidation(fn () => $queue->requeue($reservation), 'Konflik sesi');
        $reservation->update(['queue_status' => VisitRegistration::QUEUE_CALLED]);
        $rme = Rme::create([
            'id_rme' => 'RME-CONFLICT', 'id_pasien' => $reservation->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => '2026-10-26', 'registered_at' => now(), 'status_rme' => Rme::STATUS_DRAFT,
        ]);
        app(VisitRegistrationRecordService::class)->linkRme($reservation, $rme);
        $this->assertNull(app(RmeService::class)->examinationAction($rme->refresh(), $doctor));
        try {
            app(RmeService::class)->claim($rme, $doctor);
            $this->fail('Conflicting session must not start an examination.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Konflik sesi', $exception->getMessage());
        }
        $this->assertSame(Rme::STATUS_DRAFT, $rme->refresh()->status_rme);
        $this->assertSame(VisitRegistration::QUEUE_CALLED, $reservation->refresh()->queue_status);
        $this->assertSame(1, $reservation->queue_number);
    }

    public static function terminalStates(): array
    {
        return [['completed'], ['cancelled'], ['no_show']];
    }

    #[DataProvider('terminalStates')]
    public function test_past_terminal_registrations_do_not_block_future_edits_or_change_history(string $state): void
    {
        $doctor = $this->doctor();
        $first = $this->schedule($doctor, 1, '13:00', '16:00');
        $reservation = $this->reserve($doctor, $first);
        $reservation->update(['queue_status' => $state]);
        $before = $reservation->getAttributes();
        $this->at('2026-10-27 08:00');
        $this->edit($doctor, $first, 1, '08:00', '13:00');
        $second = $this->schedule($doctor, 1, '13:00', '20:00');
        $this->at('2026-11-02 12:19');
        $this->assertSame($first->id, app(DoctorScheduleService::class)->currentInterval($doctor->refresh())['schedule_id']);
        $this->assertSame($before, $reservation->refresh()->getAttributes());
    }

    public function test_cancelled_occurrence_does_not_override_todays_schedule(): void
    {
        [$doctor, $first, , $reservation] = $this->rakaConflict();
        $reservation->update(['queue_status' => VisitRegistration::QUEUE_CANCELLED]);
        $before = $reservation->getAttributes();
        $this->at('12:19');
        $this->assertSame($first->id, app(DoctorScheduleService::class)->currentInterval($doctor)['schedule_id']);
        $this->assertSame($before, $reservation->refresh()->getAttributes());
    }

    public function test_completed_occurrence_stays_authoritative_on_its_date_without_being_rewritten(): void
    {
        $doctor = $this->doctor();
        $first = $this->schedule($doctor, 1, '08:00', '10:00');
        $reservation = $this->reserve($doctor, $first);
        $reservation->update(['queue_status' => VisitRegistration::QUEUE_COMPLETED]);
        $before = $reservation->getAttributes();
        $this->at('12:19');
        $this->edit($doctor, $first, 1, '08:00', '13:00');
        $this->assertNull(app(DoctorScheduleService::class)->currentInterval($doctor->refresh()));
        $this->assertSame($before, $reservation->refresh()->getAttributes());
    }

    public function test_started_ended_no_session_and_conflict_errors_are_distinct(): void
    {
        $doctor = $this->doctor();
        $first = $this->schedule($doctor, 1, '13:00', '16:00');
        $this->reserve($doctor, $first);
        $this->at('12:19');
        $this->assertValidation(fn () => app(DoctorScheduleService::class)->walkInInterval($doctor), 'belum mulai');
        $this->assertValidation(fn () => app(VisitRegistrationRecordService::class)->create(
            $this->patient('EARLY'), $doctor, $first, '2026-10-26', VisitRegistration::SOURCE_WALK_IN,
        ), 'belum mulai');
        $this->at('16:00');
        $this->assertValidation(fn () => app(DoctorScheduleService::class)->walkInInterval($doctor), 'sudah selesai');
        $this->assertValidation(fn () => app(VisitRegistrationRecordService::class)->create(
            $this->patient('LATE'), $doctor, $first, '2026-10-26', VisitRegistration::SOURCE_WALK_IN,
        ), 'sudah selesai');
        $this->at('2026-10-27 12:19');
        $this->assertValidation(fn () => app(DoctorScheduleService::class)->walkInInterval($doctor), 'Tidak ada sesi praktik');
    }

    public function test_session_identity_and_doctor_ownership_cannot_be_bypassed(): void
    {
        $doctor = $this->doctor();
        $first = $this->schedule($doctor, 1, '08:00', '13:00');
        $later = $this->schedule($doctor, 1, '13:00', '20:00');
        $other = $this->doctor('OTHER');
        $foreign = $this->schedule($other, 1, '08:00', '20:00');
        $this->at('12:19');
        $patient = $this->patient('PATIENT');
        $this->assertValidation(fn () => app(VisitRegistrationRecordService::class)->create($patient, $doctor, $foreign, '2026-10-26'), 'Jadwal tidak sesuai');
        $this->assertValidation(fn () => app(VisitRegistrationService::class)->register($other->user, $patient->id_pasien, $doctor->id_dokter), 'Dokter kunjungan harus sesuai');
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'doctor_practice_schedule_id' => $later->id, // Walk-in cannot force an unrelated session.
        ])->assertSessionHasNoErrors();
        $this->assertSame($first->id, VisitRegistration::sole()->doctor_practice_schedule_id);
    }

    private function rakaConflict(): array
    {
        $doctor = $this->doctor();
        $first = $this->schedule($doctor, 1, '13:00', '16:00');
        $reservation = $this->reserve($doctor, $first);
        // Reproduce already-persisted legacy data; deliberately bypass the new edit guard in this fixture only.
        $first->update(['start_time' => '08:00', 'end_time' => '13:00']);
        $second = $doctor->practiceSchedules()->create(['weekday' => 1, 'start_time' => '13:00', 'end_time' => '20:00']);

        return [$doctor->refresh(), $first, $second, $reservation];
    }

    private function reserve(Dokter $doctor, DoctorPracticeSchedule $schedule): VisitRegistration
    {
        return app(VisitRegistrationRecordService::class)->create($this->patient('RESERVED'), $doctor, $schedule, '2026-10-26');
    }

    private function doctor(string $id = 'DKT002'): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create([
            'name' => 'dr. Raka Pratama', 'role' => 'dokter', 'status' => 'active',
        ])->id, 'spesialisasi' => 'umum']);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id,
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function schedule(Dokter $doctor, int $weekday, string $start, string $end): DoctorPracticeSchedule
    {
        return app(DoctorScheduleService::class)->save($doctor, ['weekday' => $weekday, 'start_time' => $start, 'end_time' => $end]);
    }

    private function edit(Dokter $doctor, DoctorPracticeSchedule $schedule, int $weekday, string $start, string $end): void
    {
        app(DoctorScheduleService::class)->save($doctor, ['weekday' => $weekday, 'start_time' => $start, 'end_time' => $end], $schedule->id);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse(str_contains($time, '-') ? $time : '2026-10-26 '.$time, 'Asia/Jakarta'));
    }

    private function assertValidation(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected validation rejection.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
