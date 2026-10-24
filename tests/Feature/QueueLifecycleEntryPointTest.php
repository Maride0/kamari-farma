<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QueueLifecycleEntryPointTest extends TestCase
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
        $this->doctor = $this->doctor('R51');
        $this->cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
    }

    public function test_cashier_active_queue_and_counters_exclude_expired_rows_without_deleting_history(): void
    {
        $expiredAbsent = $this->registration('2026-10-24', '07:00', '09:00', VisitRegistration::QUEUE_WAITING, false);
        $expiredWaiting = $this->registration('2026-10-24', '07:00', '09:00', VisitRegistration::QUEUE_WAITING);
        $expiredSkipped = $this->registration('2026-10-24', '07:00', '09:00', VisitRegistration::QUEUE_SKIPPED);
        $expiredCalled = $this->registration('2026-10-24', '07:00', '09:00', VisitRegistration::QUEUE_CALLED);
        $current = $this->registration('2026-10-24', '09:00', '12:00', VisitRegistration::QUEUE_WAITING);
        $overnight = $this->registration('2026-10-23', '22:00', '11:00', VisitRegistration::QUEUE_WAITING, true, true);
        $unfinished = $this->registration('2026-10-20', '09:00', '12:00', VisitRegistration::QUEUE_IN_SERVICE);
        $unfinished->rme->update(['status_rme' => Rme::STATUS_CLAIMED]);

        $response = $this->actingAs($this->cashier)->get(route('kasir.antrean.index'))->assertOk();
        foreach ([$current, $overnight, $unfinished] as $visible) {
            $response->assertSee($visible->id_registrasi);
        }
        foreach ([$expiredAbsent, $expiredWaiting, $expiredSkipped, $expiredCalled] as $hidden) {
            $response->assertDontSee($hidden->id_registrasi);
        }
        $this->assertSame(3, $response->viewData('reservations')->count());
        $this->assertSame(2, (int) $response->viewData('queueKpis')->waiting);
        $this->assertSame(1, (int) $response->viewData('queueKpis')->examining);

        $dashboard = $this->get(route('kasir.dashboard'))->assertOk();
        $this->assertSame(2, $dashboard->viewData('registrationsToday'));
        $this->assertSame(2, $dashboard->viewData('waitingCount'));
        $this->assertSame(1, $dashboard->viewData('examiningCount'));
        $this->assertDatabaseCount('visit_registrations', 7);
        $this->assertDatabaseCount('rmes', 7);

        $history = $this->actingAs($this->doctor->user)->get(route('dokter.ui.rme.index'))->assertOk();
        $history->assertSee($expiredWaiting->id_rme)->assertSee('Sesi Berakhir');
        $this->assertStringNotContainsString('action="'.route('dokter.ui.rme.claim', $expiredWaiting->rme).'"', $history->getContent());
    }

    public function test_rme_views_are_read_only_and_new_examination_starts_only_from_called_queue(): void
    {
        $registration = $this->registration('2026-10-24', '09:00', '12:00', VisitRegistration::QUEUE_WAITING);
        $rme = $registration->rme;
        $this->actingAs($this->doctor->user);
        $before = $this->lifecycleState();

        $index = $this->get(route('dokter.ui.rme.index'))->assertOk();
        $index->assertDontSee('+ Rekam medis')->assertSee('Menunggu Dipanggil');
        $this->assertStringNotContainsString('action="'.route('dokter.ui.rme.claim', $rme).'"', $index->getContent());
        $detail = $this->get(route('dokter.ui.rme.show', $rme))->assertOk();
        $detail->assertSee('Detail Rekam Medis')->assertSee('Menunggu Dipanggil')->assertDontSee('Mulai Pemeriksaan');
        $this->assertSame($before, $this->lifecycleState());

        $this->post('/dokter/ui/rme/'.$rme->id_rme.'/claim')->assertNotFound();
        $this->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasErrors('claim');
        $this->assertSame($before, $this->lifecycleState());

        $registration->update([
            'queue_status' => VisitRegistration::QUEUE_CALLED,
            'called_at' => now(),
        ]);
        $queue = $this->get(route('dokter.ui.antrian.index'))->assertOk();
        $this->assertStringContainsString('action="'.route('dokter.ui.rme.claim', $rme).'"', $queue->getContent());
        $this->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasNoErrors();
        $this->assertSame(Rme::STATUS_CLAIMED, $rme->refresh()->status_rme);
        $this->assertSame(VisitRegistration::QUEUE_IN_SERVICE, $registration->refresh()->queue_status);

        $claimedState = $this->lifecycleState();
        $this->get(route('dokter.ui.rme.index'))->assertOk()->assertSee('Lanjutkan Pemeriksaan');
        $this->get(route('dokter.ui.rme.show', $rme))->assertOk()->assertSee('Simpan Rekam Medis');
        $this->assertSame($claimedState, $this->lifecycleState());

        $other = $this->doctor('OTHER');
        $this->actingAs($other->user)->get(route('dokter.ui.rme.show', $rme))->assertForbidden();
        $this->assertSame($claimedState, $this->lifecycleState());

        $rme->update(['status_rme' => Rme::STATUS_FINAL]);
        $registration->update(['queue_status' => VisitRegistration::QUEUE_COMPLETED]);
        $this->actingAs($this->doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('FINAL')
            ->assertDontSee('Simpan Rekam Medis')
            ->assertDontSee('Mulai Pemeriksaan');
    }

    public function test_expired_called_and_legacy_draft_cannot_bypass_queue_start_rule(): void
    {
        $expired = $this->registration('2026-10-24', '07:00', '09:00', VisitRegistration::QUEUE_CALLED);
        $patient = $this->patient();
        $legacy = Rme::create([
            'id_rme' => 'RME-R51-LEGACY',
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => '2026-10-24',
            'status_rme' => Rme::STATUS_DRAFT,
        ]);

        $this->actingAs($this->doctor->user);
        foreach ([$expired->rme, $legacy] as $rme) {
            $this->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasErrors('claim');
            $this->assertSame(Rme::STATUS_DRAFT, $rme->refresh()->status_rme);
        }
    }

    private function registration(
        string $date,
        string $start,
        string $end,
        string $status,
        bool $arrived = true,
        bool $overnight = false,
    ): VisitRegistration {
        $id = 'R51-'.++$this->sequence;
        $patient = $this->patient($id);
        $rme = Rme::create([
            'id_rme' => 'RME-'.$id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => $date,
            'status_rme' => $status === VisitRegistration::QUEUE_IN_SERVICE ? Rme::STATUS_CLAIMED : Rme::STATUS_DRAFT,
        ]);
        $endDate = $overnight ? CarbonImmutable::parse($date)->addDay()->toDateString() : $date;

        return VisitRegistration::create([
            'id_registrasi' => 'REG-'.$id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter,
            'id_rme' => $rme->id_rme,
            'service_date' => $date,
            'session_start_at' => $date.' '.$start,
            'session_end_at' => $endDate.' '.$end,
            'queue_number' => $this->sequence,
            'source' => VisitRegistration::SOURCE_RESERVATION,
            'attendance_status' => $arrived ? VisitRegistration::ATTENDANCE_ARRIVED : VisitRegistration::ATTENDANCE_NOT_ARRIVED,
            'queue_status' => $status,
            'queue_positioned_at' => $date.' '.$start,
            'reserved_at' => $date.' '.$start,
            'checked_in_at' => $arrived ? $date.' '.$start : null,
            'called_at' => in_array($status, [VisitRegistration::QUEUE_CALLED, VisitRegistration::QUEUE_IN_SERVICE], true) ? $date.' '.$start : null,
            'started_at' => $status === VisitRegistration::QUEUE_IN_SERVICE ? $date.' '.$start : null,
        ])->refresh();
    }

    private function doctor(string $suffix): Dokter
    {
        return Dokter::create([
            'id_dokter' => 'DKT-'.$suffix,
            'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function patient(?string $id = null): Pasien
    {
        $id ??= 'PAT-R51-'.++$this->sequence;

        return Pasien::create([
            'id_pasien' => $id,
            'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Pasien '.$id,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
    }

    private function lifecycleState(): string
    {
        return json_encode([
            DB::table('rmes')->orderBy('id_rme')->get(),
            DB::table('visit_registrations')->orderBy('id_registrasi')->get(),
        ], JSON_THROW_ON_ERROR);
    }
}
