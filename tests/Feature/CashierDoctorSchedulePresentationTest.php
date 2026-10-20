<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\User;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CashierDoctorSchedulePresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:30:00', 'Asia/Jakarta'));
    }

    public function test_doctors_are_grouped_once_with_independent_ordered_intervals_statuses_and_capacities(): void
    {
        // Insert doctors and sessions out of display order.
        $single = $this->doctor('D2', 'dr. Ario');
        $multiple = $this->doctor('D1', 'dr. Raka');
        $offToday = $this->doctor('D3', 'dr. Alya');
        $schedules = app(DoctorScheduleService::class);
        $later = $schedules->save($multiple, ['weekday' => 2, 'start_time' => '17:00', 'end_time' => '20:00']);
        $current = $schedules->save($multiple, ['weekday' => 2, 'start_time' => '10:00', 'end_time' => '13:00']);
        $ended = $schedules->save($single, ['weekday' => 2, 'start_time' => '08:00', 'end_time' => '09:00']);
        $schedules->save($offToday, ['weekday' => 3, 'start_time' => '08:00', 'end_time' => '11:00']);
        $patient = Pasien::create(['id_pasien' => 'P1', 'no_rm' => 'RM1', 'nama_pasien' => 'Pasien', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        app(VisitRegistrationRecordService::class)->create($patient, $multiple, $later, '2026-10-20');
        $before = DB::table('doctor_practice_schedules')->orderBy('id')->get()->toJson();

        $xpath = $this->page();
        $rows = $xpath->query('//tr[@data-doctor-id]');
        $this->assertSame(['D1', 'D2', 'D3'], array_map(fn ($row) => $row->getAttribute('data-doctor-id'), iterator_to_array($rows)));
        $this->assertSame(['Dokter', 'Jadwal Hari Ini'], array_map(fn ($th) => trim($th->textContent), iterator_to_array($xpath->query('//section[@aria-labelledby="today-schedules"]//th'))));
        foreach (['D1' => 'dr. Raka', 'D2' => 'dr. Ario', 'D3' => 'dr. Alya'] as $id => $name) {
            $this->assertSame(1, $xpath->query('//tr[@data-doctor-id="'.$id.'"]')->length);
            $this->assertSame($name, trim($xpath->query('//tr[@data-doctor-id="'.$id.'"]/td[1]')->item(0)->textContent));
        }
        $intervals = $xpath->query('//tr[@data-doctor-id="D1"]//div[@data-schedule-id]');
        $this->assertSame([(string) $current->id, (string) $later->id], array_map(fn ($node) => $node->getAttribute('data-schedule-id'), iterator_to_array($intervals)));
        $this->assertInterval($xpath, $current->id, '10:00–13:00', 'Sedang Praktik', '0/18 pasien');
        $this->assertInterval($xpath, $later->id, '17:00–20:00', 'Belum Praktik', '1/18 pasien');
        $this->assertInterval($xpath, $ended->id, '08:00–09:00', 'Selesai', '0/6 pasien');
        $this->assertSame(0, $xpath->query('//tr[@data-doctor-id="D3"]//div[@data-schedule-id]')->length);
        $this->assertStringContainsString('Tidak praktik hari ini', $xpath->query('//tr[@data-doctor-id="D3"]/td[2]')->item(0)->textContent);
        $this->assertSame($before, DB::table('doctor_practice_schedules')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('visit_registrations', 1);
        $this->assertDatabaseCount('rmes', 0);
    }

    public function test_overnight_carryover_keeps_its_status_capacity_and_next_day_label_in_the_same_doctor_row(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-20 01:00:00', 'Asia/Jakarta'));
        $doctor = $this->doctor('D1', 'dr. Malam');
        $schedules = app(DoctorScheduleService::class);
        $later = $schedules->save($doctor, ['weekday' => 2, 'start_time' => '17:00', 'end_time' => '20:00']);
        $night = $schedules->save($doctor, ['weekday' => 1, 'start_time' => '22:00', 'end_time' => '02:00']);
        $xpath = $this->page();
        $this->assertSame(1, $xpath->query('//tr[@data-doctor-id]')->length);
        $this->assertInterval($xpath, $night->id, '22:00–02:00 (+1 hari)', 'Sedang Praktik', '0/24 pasien');
        $this->assertInterval($xpath, $later->id, '17:00–20:00', 'Belum Praktik', '0/18 pasien');
        $this->assertSame((string) $night->id, $xpath->query('//div[@data-schedule-id]')->item(0)->getAttribute('data-schedule-id'));
    }

    public function test_unconfigured_capacity_and_inactive_doctor_status_remain_interval_specific(): void
    {
        $doctor = $this->doctor('D1', 'dr. Tidak Aktif');
        $doctor->update(['standard_service_duration_minutes' => null]);
        $doctor->user->update(['status' => 'inactive']);
        $schedule = app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => '10:00', 'end_time' => '13:00']);
        $xpath = $this->page();
        $this->assertSame(1, $xpath->query('//tr[@data-doctor-id]')->length);
        $text = $xpath->query('//div[@data-schedule-id="'.$schedule->id.'"]')->item(0)->textContent;
        $this->assertStringContainsString('Tidak Praktik', $text);
        $this->assertStringContainsString('Estimasi kapasitas belum diatur', $text);
        $this->assertStringNotContainsString('Tidak praktik hari ini', $text);
    }

    private function doctor(string $id, string $name): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['name' => $name, 'role' => 'dokter', 'status' => 'active'])->id, 'standard_service_duration_minutes' => 10]);
    }

    private function page(): \DOMXPath
    {
        $html = $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']))
            ->get(route('kasir.pendaftaran.index'))->assertOk()->assertSee('Lihat Jadwal Lengkap')->assertSee('Simpan Pendaftaran')->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }

    private function assertInterval(\DOMXPath $xpath, int $id, string $time, string $status, string $capacity): void
    {
        $nodes = $xpath->query('//div[@data-schedule-id="'.$id.'"]');
        $this->assertSame(1, $nodes->length);
        $text = $nodes->item(0)->textContent;
        $this->assertStringContainsString($time, $text);
        $this->assertStringContainsString($status, $text);
        $this->assertStringContainsString('Estimasi kapasitas · '.$capacity, $text);
    }
}
