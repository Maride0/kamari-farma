<?php

namespace Tests\Feature;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\KasirDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KasirOperationalDashboardTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private Dokter $doctor;

    private DoctorPracticeSchedule $morning;

    private DoctorPracticeSchedule $afternoon;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:30', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']));
        $this->doctor = $this->doctor('DKT001');
        $this->morning = $this->schedule($this->doctor, '09:00', '12:00');
        $this->afternoon = $this->schedule($this->doctor, '14:00', '17:00');
    }

    public function test_fresh_dashboard_has_real_zero_states_and_no_fake_rows_or_get_side_effects(): void
    {
        $response = $this->get(route('kasir.dashboard'))->assertOk();
        foreach (['Belum ada tindakan kasir yang perlu ditangani.', 'Belum ada pasien yang siap diproses.', 'Belum ada transaksi yang menunggu penyelesaian.'] as $message) {
            $response->assertSee($message);
        }
        foreach (['registrationsToday', 'waitingCount', 'examiningCount', 'pendingCount', 'successfulGross', 'successfulTransactions'] as $key) {
            $this->assertSame(0, $response->viewData($key));
        }
        $response->assertDontSee('Antrean Aktif')->assertDontSee('data-active-queues', false)
            ->assertSee('Perlu Tindakan Kasir')->assertSee('Siap Diproses Kasir')->assertSee('Belum Lunas')
            ->assertSee('Ringkasan Pembayaran Hari Ini');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//a[@href="'.route('kasir.pendaftaran.index').'#queue-section" and normalize-space(.)="Lihat Semua Antrean"]')->length);
        $this->assertDatabaseCount('visit_registrations', 0);
        $this->assertDatabaseCount('transaksi_penjualans', 0);
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_operational_kpis_count_todays_active_registrations_and_arrived_waiting_only(): void
    {
        $this->registration(source: 'walk_in');
        $this->registration(attendance: 'not_arrived');
        $this->registration(status: 'in_service');
        $this->registration(status: 'called');
        $this->registration(status: 'skipped');
        foreach (['completed', 'cancelled', 'no_show'] as $status) {
            $this->registration(status: $status);
        }
        $this->registration(date: '2026-10-19');
        $this->registration(date: '2026-10-21');
        $response = $this->get(route('kasir.dashboard'))->assertOk();
        $this->assertSame(5, $response->viewData('registrationsToday'));
        $this->assertSame(1, $response->viewData('waitingCount'));
        $this->assertSame(1, $response->viewData('examiningCount'));
    }

    public function test_attention_reuses_queue_codes_and_only_shows_safe_actionable_heads(): void
    {
        $head = $this->registration();
        $next = $this->registration();
        $future = $this->registration(schedule: $this->afternoon, attendance: 'not_arrived');
        $completed = $this->registration(status: 'completed');
        $other = $this->doctor('DKT002');
        $otherHead = $this->registration(doctor: $other, schedule: $this->schedule($other, '09:00', '12:00'));
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $response = $this->get(route('kasir.dashboard'))->assertOk()->assertSee('D01A001')->assertSee('D02A001')->assertSee('Hadir • Menunggu');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(2, $xpath->query('//*[@data-attention-registration]')->length);
        $response->assertDontSee('data-dashboard-session', false)->assertDontSee('Antrean Aktif');
        foreach ([$head, $otherHead] as $row) {
            $this->assertSame(1, $xpath->query('//*[@data-attention-registration="'.$row->id_registrasi.'"]//form[contains(@action,"/panggil")]')->length);
        }
        foreach ([$next, $future] as $row) {
            $this->assertSame(0, $xpath->query('//*[@data-attention-registration="'.$row->id_registrasi.'"]//form[contains(@action,"/panggil")]')->length);
        }
        $this->assertSame(0, $xpath->query('//*[@data-attention-registration="'.$completed->id_registrasi.'"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-attention-registration]//button[@disabled]')->length);
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
    }

    public function test_doctor_wide_busy_guard_is_reused_across_sessions_without_changing_states(): void
    {
        foreach (['called', 'in_service'] as $state) {
            $busy = $this->registration(status: $state);
            $waiting = $this->registration(schedule: $this->afternoon);
            $response = $this->get(route('kasir.dashboard'))->assertOk();
            $xpath = $this->xpath($response->getContent());
            $this->assertSame(0, $xpath->query('//form[contains(@action,"/panggil")]')->length);
            $this->assertSame($state, $busy->refresh()->queue_status);
            $this->assertSame('waiting', $waiting->refresh()->queue_status);
            $busy->update(['queue_status' => 'completed']);
            $waiting->update(['queue_status' => 'completed']);
        }
    }

    public function test_overnight_scope_includes_only_previous_occurrences_still_open_now(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-20 01:00', 'Asia/Jakarta'));
        $night = $this->schedule($this->doctor, '22:00', '02:00', 1);
        $carryover = $this->registration(schedule: $night, date: '2026-10-19');
        $ended = $this->registration(date: '2026-10-19');
        $tomorrow = $this->registration(date: '2026-10-21');
        $response = $this->get(route('kasir.dashboard'))->assertOk()->assertSee('19-10-2026');
        $ids = $response->viewData('attentionRows')->pluck('id_registrasi')->all();
        $this->assertContains($carryover->id_registrasi, $ids);
        $this->assertNotContains($ended->id_registrasi, $ids);
        $this->assertNotContains($tomorrow->id_registrasi, $ids);
        $this->assertSame(1, $response->viewData('waitingCount'));
        $this->assertSame(0, $response->viewData('registrationsToday'));
    }

    public function test_attention_contains_checkin_requeue_and_eligible_head_not_ordinary_waiters(): void
    {
        $absent = $this->registration(attendance: 'not_arrived');
        $head = $this->registration();
        $skipped = $this->registration(status: 'skipped');
        $future = $this->registration(schedule: $this->afternoon, attendance: 'not_arrived');
        foreach (range(1, 8) as $i) {
            $this->registration();
        }
        $response = $this->get(route('kasir.dashboard'))->assertOk();
        $ids = $response->viewData('attentionRows')->pluck('id_registrasi')->all();
        $this->assertEqualsCanonicalizing([$absent->id_registrasi, $head->id_registrasi, $skipped->id_registrasi], $ids);
        $this->assertNotContains($future->id_registrasi, $ids);
        $this->assertSame(3, $response->viewData('attentionCount'));
        $xpath = $this->xpath($response->getContent());
        foreach ([$absent->id_registrasi => 'Tandai Hadir', $head->id_registrasi => 'Panggil', $skipped->id_registrasi => 'Masukkan Kembali'] as $id => $label) {
            $this->assertStringContainsString($label, $xpath->query('//*[@data-attention-registration="'.$id.'"]')->item(0)->textContent);
        }
    }

    public function test_attention_is_bounded_and_does_not_become_a_full_queue_list(): void
    {
        foreach (range(1, 7) as $i) {
            $doctor = $i === 1 ? $this->doctor : $this->doctor('DKT00'.$i);
            $schedule = $i === 1 ? $this->morning : $this->schedule($doctor, '09:00', '12:00');
            $this->registration(doctor: $doctor, schedule: $schedule);
            $this->registration(doctor: $doctor, schedule: $schedule, status: $i === 7 ? 'in_service' : 'waiting');
        }
        $response = $this->get(route('kasir.dashboard'))->assertOk()->assertSee('1 tindakan lainnya')->assertDontSee('Antrean Aktif');
        $this->assertSame(6, $response->viewData('attentionCount'));
        $this->assertSame(5, $response->viewData('attentionRows')->count());
        $this->assertSame(5, $this->xpath($response->getContent())->query('//*[@data-attention-registration]')->length);
        $response->assertDontSee('data-dashboard-session', false);
    }

    public function test_final_visit_handoff_and_unpaid_work_are_disjoint_and_paid_visits_are_absent(): void
    {
        $ready = $this->rme();
        $noRx = $this->rme();
        $ready->eResep()->create(['id_eresep' => 'RX-FINAL', 'id_pasien' => $ready->id_pasien, 'tgl_eresep' => '2026-10-20', 'status_eresep' => 'final']);
        // Explicit assignment is needed because the lifecycle field is guarded on some models.
        $ready->eResep->forceFill(['status_eresep' => 'final'])->save();
        $draftRx = $this->rme();
        $draftRx->eResep()->create(['id_eresep' => 'RX-DRAFT', 'id_pasien' => $draftRx->id_pasien, 'tgl_eresep' => '2026-10-20']);
        $unpaidVisit = $this->rme();
        $unpaid = $this->transaction($unpaidVisit);
        $paidVisit = $this->rme();
        $paid = $this->transaction($paidVisit);
        $this->payment($paid, 'paid_by_customer', 'SUCCESS', paid: true);
        $draftRme = $this->rme('draft');
        $before = TransaksiPenjualan::count();
        $response = $this->get(route('kasir.dashboard'))->assertOk();
        $this->assertEqualsCanonicalizing([$ready->id_rme, $noRx->id_rme], $response->viewData('readyVisits')->pluck('id_rme')->all());
        $this->assertSame([$unpaid->id_transaksi], $response->viewData('pendingTransactions')->pluck('id_transaksi')->all());
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//*[@data-ready-rme="'.$ready->id_rme.'"]//form[@action="'.route('kasir.pos.transaksi.create').'"]/input[@name="id_rme"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-ready-rme="'.$unpaidVisit->id_rme.'"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-ready-rme="'.$paidVisit->id_rme.'"]')->length);
        $this->assertSame($before, TransaksiPenjualan::count());
        $this->assertSame('draft', $draftRme->refresh()->status_rme);
    }

    public function test_latest_attempt_ties_are_deterministic_and_any_authoritative_success_excludes_unpaid_work(): void
    {
        $retry = $this->transaction();
        $this->payment($retry, 'expired', 'Z-OLD');
        $current = $this->payment($retry, 'unpaid', 'A-NEW');
        $failed = $this->transaction();
        $this->payment($failed, 'failed', 'FAIL');
        $expired = $this->transaction();
        $this->payment($expired, 'expired', 'EXPIRED');
        $none = $this->transaction();
        $paid = $this->transaction();
        $this->payment($paid, 'paid_by_customer', 'PAID', paid: true);
        $this->payment($paid, 'failed', 'LATER-FAIL');
        $response = $this->get(route('kasir.dashboard'))->assertOk()->assertSee('QRIS aktif')->assertSee('QRIS gagal')->assertSee('QRIS kedaluwarsa');
        $this->assertSame(4, $response->viewData('pendingCount'));
        $rows = $response->viewData('pendingTransactions')->keyBy('id_transaksi');
        $this->assertSame($current->id_pembayaran, $rows[$retry->id_transaksi]->dashboard_payment->id_pembayaran);
        $this->assertCount(4, $rows);
        $this->assertFalse($rows->has($paid->id_transaksi));
        foreach (['pending', 'created', 'authorize', 'cancel', 'deny', 'failure'] as $status) {
            $payment = new Pembayaran(['metode_pembayaran' => 'qris', 'status_pembayaran' => $status]);
            $this->assertStringContainsString(in_array($status, ['pending', 'created', 'authorize']) ? 'aktif' : 'gagal', KasirDashboardService::paymentStatus($payment));
        }
    }

    public function test_query_count_does_not_grow_with_queue_or_payment_rows_and_lists_stay_bounded(): void
    {
        $this->registration();
        $this->registration();
        $this->payment($this->transaction($this->rme()), 'unpaid', 'BASE');
        $this->get(route('kasir.dashboard'))->assertOk(); // Warm framework/view caches.
        DB::enableQueryLog();
        $this->get(route('kasir.dashboard'))->assertOk();
        $baseline = count(DB::getQueryLog());
        DB::disableQueryLog();
        foreach (range(1, 12) as $i) {
            $this->registration();
            $this->payment($this->transaction($this->rme()), 'failed', 'MORE-'.$i);
        }
        foreach (range(1, 8) as $i) {
            $this->rme();
        }
        // Both sizes should have the same relationships/SQL batches; ready visits add only their fixed eager-load batches.
        $this->get(route('kasir.dashboard'))->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->get(route('kasir.dashboard'))->assertOk();
        $expanded = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($baseline + 5, $expanded);
        $this->assertSame(5, $response->viewData('pendingTransactions')->count());
        $this->assertSame(13, $response->viewData('pendingCount'));
        $this->assertSame(5, $response->viewData('readyVisits')->count());
        $this->assertSame(8, $response->viewData('readyCount'));
        $this->assertLessThanOrEqual(5, $this->xpath($response->getContent())->query('//*[@data-attention-registration]')->length);
    }

    private function doctor(string $id): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['name' => 'Dokter '.$id, 'role' => 'dokter', 'status' => 'active'])->id]);
    }

    private function schedule(Dokter $doctor, string $start, string $end, int $weekday = 2): DoctorPracticeSchedule
    {
        return app(DoctorScheduleService::class)->save($doctor, ['weekday' => $weekday, 'start_time' => $start, 'end_time' => $end]);
    }

    private function patient(): Pasien
    {
        $id = 'P-DASH-'.++$this->sequence;

        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function registration(?Dokter $doctor = null, ?DoctorPracticeSchedule $schedule = null, string $status = 'waiting', string $attendance = 'arrived', string $date = '2026-10-20', string $source = 'reservation'): VisitRegistration
    {
        $doctor ??= $this->doctor;
        $schedule ??= $this->morning;
        $patient = $this->patient();
        $start = CarbonImmutable::parse($date.' '.$schedule->start_time, 'Asia/Jakarta');
        $end = CarbonImmutable::parse($date.' '.$schedule->end_time, 'Asia/Jakarta');
        if ($end <= $start) {
            $end = $end->addDay();
        }
        $number = 1 + (int) VisitRegistration::where('doctor_practice_schedule_id', $schedule->id)->whereDate('service_date', $date)->max('queue_number');

        return VisitRegistration::create(['id_registrasi' => 'REG-DASH-'.$this->sequence, 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'doctor_practice_schedule_id' => $schedule->id, 'service_date' => $date, 'session_start_at' => $start, 'session_end_at' => $end, 'queue_number' => $number, 'source' => $source, 'attendance_status' => $attendance, 'queue_status' => $status, 'queue_positioned_at' => CarbonImmutable::parse($date.' 09:00', 'Asia/Jakarta')]);
    }

    private function rme(string $status = 'final'): Rme
    {
        $patient = $this->patient();

        return Rme::create(['id_rme' => 'RME-DASH-'.$this->sequence, 'id_pasien' => $patient->id_pasien, 'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => '2026-10-20', 'status_rme' => $status]);
    }

    private function transaction(?Rme $rme = null): TransaksiPenjualan
    {
        $id = 'TRX-DASH-'.++$this->sequence;

        return TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id, 'id_rme' => $rme?->id_rme, 'id_pasien' => $rme?->id_pasien, 'id_dokter' => $rme?->id_dokter, 'tgl_transaksi' => '2026-10-20', 'subtotal' => 10000, 'total' => 10000, 'diskon' => 0, 'status_pembayaran' => 'unpaid']);
    }

    private function payment(TransaksiPenjualan $transaction, string $status, string $suffix, bool $paid = false): Pembayaran
    {
        return Pembayaran::create(['id_pembayaran' => 'PAY-'.$suffix, 'id_transaksi' => $transaction->id_transaksi, 'metode_pembayaran' => 'qris', 'status_pembayaran' => $status, 'gross_amount' => 10000, 'net_amount' => 10000, 'tgl_pembayaran' => $paid ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }
}
