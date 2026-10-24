<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationQueueService;
use App\Services\VisitRegistrationRecordService;
use App\View\QueueNumber;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QueuePresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 09:00', 'Asia/Jakarta'));
    }

    public function test_padding_is_minimum_width_without_changing_the_integer(): void
    {
        foreach ([1 => '001', 2 => '002', 9 => '009', 10 => '010', 99 => '099', 100 => '100', 1000 => '1000'] as $number => $display) {
            $this->assertSame($display, QueueNumber::pad($number));
            $this->assertIsInt($number);
        }
    }

    public function test_cashier_nests_separate_sessions_under_one_doctor_and_preserves_row_order_and_records(): void
    {
        [$doctor, $morning, $evening] = $this->sessions();
        $first = $this->registration($doctor, $morning, 'P1');
        $second = $this->registration($doctor, $morning, 'P2');
        $second->update(['queue_number' => 10]);
        $third = $this->registration($doctor, $morning, 'P3');
        $third->update(['queue_number' => 100]);
        $late = $this->registration($doctor, $evening, 'P4');
        $other = Dokter::create(['id_dokter' => 'DKT002', 'user_id' => User::factory()->create(['name' => 'dr. Lain', 'role' => 'dokter', 'status' => 'active'])->id]);
        $otherSession = app(DoctorScheduleService::class)->save($other, ['weekday' => 2, 'start_time' => '20:00', 'end_time' => '23:00']);
        $this->registration($other, $otherSession, 'P5');
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $response = $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']))->get(route('kasir.antrean.index'))->assertOk();
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(2, $xpath->query('//section[@data-queue-doctor]')->length);
        $doctorSection = '//section[@data-queue-doctor="DKT001"]';
        $this->assertSame(1, $xpath->query($doctorSection.'/h4[text()="dr. Contoh"]')->length);
        $groups = $xpath->query($doctorSection.'//section[@data-queue-group]');
        $this->assertSame(2, $groups->length);
        foreach (['10:00–13:00', '17:00–20:00'] as $i => $label) {
            $this->assertStringContainsString('Sesi '.$label, $groups->item($i)->textContent);
        }
        $rows = $xpath->query('.//tbody/tr', $groups->item(0));
        $this->assertSame([$first->id_registrasi, $second->id_registrasi, $third->id_registrasi], array_map(fn ($row) => $row->getAttribute('data-registration-id'), iterator_to_array($rows)));
        $this->assertSame(['D01A001', 'D01A010', 'D01A100'], array_map(fn ($row) => trim($xpath->query('./td[1]', $row)->item(0)->textContent), iterator_to_array($rows)));
        $this->assertSame('D01B001', trim($xpath->query('.//tbody/tr/td[1]', $groups->item(1))->item(0)->textContent));
        $this->assertSame($late->id_registrasi, $xpath->query('.//tbody/tr', $groups->item(1))->item(0)->getAttribute('data-registration-id'));
        $this->assertStringContainsString('Belum Hadir • Menunggu', $rows->item(0)->textContent);
        $this->assertSame(0, $xpath->query('.//td[3]//span', $rows->item(0))->length);
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
        $this->assertIsInt($first->refresh()->queue_number);
    }

    public function test_reservation_result_and_doctor_queue_use_the_same_padding_with_session_context(): void
    {
        [$doctor, $morning, $evening] = $this->sessions();
        $first = $this->registration($doctor, $morning, 'P1');
        $queue = app(VisitRegistrationQueueService::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:30', 'Asia/Jakarta'));
        $queue->checkIn($first);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 17:30', 'Asia/Jakarta'));
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $patient = Pasien::create(['id_pasien' => 'P2', 'no_rm' => 'P2', 'nama_pasien' => 'P2', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $walkInRme = app(\App\Services\VisitRegistrationService::class)->register($cashier, $patient->id_pasien, $doctor->id_dokter);
        $second = $walkInRme->visitRegistration;
        $this->actingAs($cashier)->withSession(['reservation_success' => [
            'id_registrasi' => $first->id_registrasi, 'queue_number' => 1, 'doctor' => 'dr. Contoh',
            'service_date' => '20-10-2026', 'session' => '10:00–13:00',
        ]])->get(route('kasir.pendaftaran.index'))->assertOk()->assertSee('Nomor Antrean: <strong>D01A001</strong>', false);
        $before = [$first->refresh()->toArray(), $second->refresh()->toArray()];
        $response = $this->actingAs($doctor->user)->get(route('dokter.ui.antrian.index'))->assertOk()->assertDontSee('Waktu Masuk')->assertDontSee('data-queue-entry-time', false);
        $xpath = $this->xpath($response->getContent());
        $this->assertNull($xpath->query('//tr[@data-rme-id="'.$first->id_rme.'"]')->item(0));
        $cell = $xpath->query('//tr[@data-rme-id="'.$second->id_rme.'"]/td[@data-queue-context]')->item(0);
        $this->assertStringContainsString('D01B001', $cell->textContent);
        $this->assertStringContainsString('17:00–20:00', $cell->textContent);
        $this->assertStringContainsString('20-10-2026', $cell->textContent);
        $this->assertSame($before[0], $first->refresh()->toArray());
        $this->assertSame($before[1], $second->refresh()->toArray());
        $response->assertSee('Dokter: dr. Contoh');
        $cashierHtml = $this->actingAs($cashier)->get(route('kasir.antrean.index'))->assertOk()->getContent();
        $cashierXpath = $this->xpath($cashierHtml);
        $this->assertNull($cashierXpath->query('//tr[@data-registration-id="'.$first->id_registrasi.'"]')->item(0));
        $this->assertSame('D01B001', trim($cashierXpath->query('//tr[@data-registration-id="'.$second->id_registrasi.'"]/td[1]')->item(0)->textContent));
        $first->update(['queue_status' => VisitRegistration::QUEUE_COMPLETED]);
        $doctorHtml = $this->actingAs($doctor->user)->get(route('dokter.ui.antrian.index'))->assertOk()->getContent();
        $this->assertStringContainsString('D01B001', $doctorHtml);
    }

    public function test_requeue_position_is_preserved_in_both_role_views_without_renumbering(): void
    {
        [$doctor, $morning] = $this->sessions();
        $first = $this->registration($doctor, $morning, 'P1');
        $second = $this->registration($doctor, $morning, 'P2');
        $queue = app(VisitRegistrationQueueService::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:30', 'Asia/Jakarta'));
        $queue->checkIn($first);
        $queue->checkIn($second);
        $queue->call($first);
        $queue->skip($first);
        $this->travel(1)->minutes();
        $queue->requeue($first);
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $cashierHtml = $this->actingAs($cashier)->get(route('kasir.antrean.index'))->assertOk()->getContent();
        $xpath = $this->xpath($cashierHtml);
        $rows = $xpath->query('//section[@data-queue-group]//tbody/tr');
        $this->assertSame([$second->id_registrasi, $first->id_registrasi], array_map(fn ($row) => $row->getAttribute('data-registration-id'), iterator_to_array($rows)));
        $this->assertStringContainsString('D01A001', $rows->item(1)->textContent);
        $this->assertStringContainsString('Hadir • Menunggu', $rows->item(1)->textContent);
        $response = $this->actingAs($doctor->user)->get(route('dokter.ui.antrian.index'))->assertOk()->assertDontSee('Waktu Masuk')->assertDontSee('data-queue-entry-time', false);
        $this->assertSame([$second->refresh()->id_rme, $first->refresh()->id_rme], $response->viewData('rmes')->pluck('id_rme')->all());
        $this->assertSame(1, $first->queue_number);
        $this->assertSame(2, $second->queue_number);
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
    }

    public function test_session_letters_include_empty_earlier_sessions_and_do_not_depend_on_creation_or_visible_row_order(): void
    {
        [$doctor, $morning, $evening] = $this->sessions();
        $eveningRow = $this->registration($doctor, $evening, 'P1');
        $this->assertSame('D01B001', QueueNumber::forRegistrations([$eveningRow])->format($eveningRow));
        $morningRow = $this->registration($doctor, $morning, 'P2');
        $formatter = QueueNumber::forRegistrations([$eveningRow, $morningRow]);
        $this->assertSame('D01A001', $formatter->format($morningRow));
        $this->assertSame('D01B001', $formatter->format($eveningRow));
        // Persisted session bounds remain the presentation source after recurring times change.
        app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => '21:00', 'end_time' => '23:00'], $morning->id);
        $formatter = QueueNumber::forRegistrations([$morningRow, $eveningRow]);
        $this->assertSame('D01A001', $formatter->format($morningRow));
        $this->assertSame('D01B001', $formatter->format($eveningRow));
    }

    public function test_doctor_prefixes_future_doctors_and_legacy_fallback_are_deterministic(): void
    {
        foreach (['DKT001' => 'D01', 'DKT002' => 'D02', 'DKT003' => 'D03', 'DKT004' => 'D04', 'DKT010' => 'D10', 'DKT125' => 'D125', 'legacy' => ''] as $id => $prefix) {
            $doctor = Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
            $schedule = app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => '08:00', 'end_time' => '11:00']);
            $row = $this->registration($doctor, $schedule, $id);
            foreach ([1 => '001', 3 => '003', 9 => '009', 10 => '010', 100 => '100', 1000 => '1000'] as $number => $padded) {
                $row->update(['queue_number' => $number]);
                $this->assertSame(($prefix ? $prefix.'A' : '').$padded, QueueNumber::forRegistrations([$row])->format($row));
                $this->assertSame($number, $row->refresh()->queue_number);
            }
        }
        $legacy = new VisitRegistration(['id_registrasi' => 'missing-session', 'id_dokter' => 'DKT001', 'service_date' => '2026-10-20', 'queue_number' => 1]);
        $this->assertSame('001', QueueNumber::forRegistrations([$legacy])->format($legacy));
    }

    public function test_overnight_lettering_uses_service_date_instead_of_the_day_after_midnight(): void
    {
        [$doctor] = $this->sessions();
        $this->travelTo(CarbonImmutable::parse('2026-10-19 09:00', 'Asia/Jakarta'));
        $schedules = app(DoctorScheduleService::class);
        $night = $schedules->save($doctor, ['weekday' => 1, 'start_time' => '22:00', 'end_time' => '02:00']);
        $schedules->save($doctor, ['weekday' => 1, 'start_time' => '08:00', 'end_time' => '11:00']);
        $patient = Pasien::create(['id_pasien' => 'NIGHT', 'no_rm' => 'NIGHT', 'nama_pasien' => 'Night', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $row = app(VisitRegistrationRecordService::class)->create($patient, $doctor, $night, '2026-10-19');
        $this->assertSame('D01B001', QueueNumber::forRegistrations([$row])->format($row));
        $this->travelTo(CarbonImmutable::parse('2026-10-20 01:00', 'Asia/Jakarta'));
        app(VisitRegistrationQueueService::class)->checkIn($row);
        $row->refresh();
        $this->assertSame('D01B001', QueueNumber::forRegistrations([$row])->format($row));
        $this->actingAs($doctor->user)->get(route('dokter.ui.antrian.index'))->assertOk()->assertSee('D01B001')->assertSee('(+1 hari)');
    }

    public function test_cashier_keeps_doctors_together_and_sessions_chronological_regardless_of_queue_position_times(): void
    {
        [$ario, $firstSession, $laterSession] = $this->sessions();
        app(DoctorScheduleService::class)->save($ario, ['weekday' => 2, 'start_time' => '13:00', 'end_time' => '16:00'], $firstSession->id);
        $alya = Dokter::create(['id_dokter' => 'DKT003', 'user_id' => User::factory()->create(['name' => 'dr. Alya', 'role' => 'dokter', 'status' => 'active'])->id]);
        $alyaSession = app(DoctorScheduleService::class)->save($alya, ['weekday' => 2, 'start_time' => '08:00', 'end_time' => '15:30']);
        $alyaLater = app(DoctorScheduleService::class)->save($alya, ['weekday' => 2, 'start_time' => '18:00', 'end_time' => '22:00']);
        // Earlier reservations are not effective queue entrants until marked arrived.
        $pending = $this->registration($ario, $laterSession, 'PENDING');
        $this->registration($alya, $alyaLater, 'PENDING2');
        $queue = app(VisitRegistrationQueueService::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 13:12', 'Asia/Jakarta'));
        $maryam = $this->registration($ario, $firstSession, 'MARYAM');
        $queue->checkIn($maryam);
        $this->travel(1)->minutes();
        $following = $this->registration($ario, $firstSession, 'FOLLOWING');
        $queue->checkIn($following);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 13:27', 'Asia/Jakarta'));
        $salma = $this->registration($alya, $alyaSession, 'SALMA');
        $queue->checkIn($salma);
        $before = VisitRegistration::orderBy('id_registrasi')->get()->toJson();
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $response = $this->actingAs($cashier)->get(route('kasir.antrean.index'))->assertOk()->assertDontSee('Waktu Masuk')->assertDontSee('data-queue-entry-time', false);
        $xpath = $this->xpath($response->getContent());
        $blocks = $xpath->query('//section[@data-queue-group]');
        $this->assertSame([(string) $alyaSession->id, (string) $alyaLater->id, (string) $firstSession->id, (string) $laterSession->id], array_map(fn ($block) => $block->getAttribute('data-schedule-id'), iterator_to_array($blocks)));
        $rows = $xpath->query('.//tbody/tr', $blocks->item(2));
        $this->assertSame([$maryam->id_registrasi, $following->id_registrasi], array_map(fn ($row) => $row->getAttribute('data-registration-id'), iterator_to_array($rows)));
        $this->assertStringContainsString('D01A001', $rows->item(0)->textContent);
        $this->assertStringContainsString('Hadir • Menunggu', $rows->item(0)->textContent);
        // Each chronological session still sits below its own doctor's heading.
        foreach ($blocks as $block) {
            $doctorSection = $block->parentNode;
            $this->assertSame($doctorSection->getAttribute('data-queue-doctor'), VisitRegistration::where('doctor_practice_schedule_id', $block->getAttribute('data-schedule-id'))->firstOrFail()->id_dokter);
        }
        $this->assertSame($before, VisitRegistration::orderBy('id_registrasi')->get()->toJson());
        $this->assertSame('09:00', $pending->refresh()->queue_positioned_at->format('H:i'));

        // Changing queue-position timestamps must not move doctor/session blocks.
        $salma->update(['queue_positioned_at' => $maryam->refresh()->queue_positioned_at]);
        $tied = $this->actingAs($cashier)->get(route('kasir.antrean.index'))->assertOk();
        $tiedBlocks = $this->xpath($tied->getContent())->query('//section[@data-queue-group]');
        $this->assertSame([(string) $alyaSession->id, (string) $alyaLater->id, (string) $firstSession->id, (string) $laterSession->id], array_map(fn ($block) => $block->getAttribute('data-schedule-id'), iterator_to_array($tiedBlocks)));
    }

    private function sessions(): array
    {
        $doctor = Dokter::create(['id_dokter' => 'DKT001', 'user_id' => User::factory()->create(['name' => 'dr. Contoh', 'role' => 'dokter', 'status' => 'active'])->id]);
        $schedules = app(DoctorScheduleService::class);

        return [$doctor,
            $schedules->save($doctor, ['weekday' => 2, 'start_time' => '10:00', 'end_time' => '13:00']),
            $schedules->save($doctor, ['weekday' => 2, 'start_time' => '17:00', 'end_time' => '20:00']),
        ];
    }

    private function registration(Dokter $doctor, $schedule, string $patientId, string $source = VisitRegistration::SOURCE_RESERVATION): VisitRegistration
    {
        $patient = Pasien::create(['id_pasien' => $patientId, 'no_rm' => $patientId, 'nama_pasien' => $patientId, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);

        return app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, '2026-10-20', $source);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }
}
