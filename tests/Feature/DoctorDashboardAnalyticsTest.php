<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Icd10Code;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorDashboardAnalyticsService;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationQueueService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DoctorDashboardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private Dokter $doctor;

    private Dokter $otherDoctor;

    private Pasien $patient;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        // Still the previous UTC date: period boundaries must use the application calendar.
        $this->travelTo(CarbonImmutable::parse('2026-10-20 00:30:00', 'Asia/Jakarta'));
        $this->doctor = $this->doctor('OWN');
        $this->otherDoctor = $this->doctor('OTHER');
        $this->patient = $this->patient('P1');
        $this->actingAs($this->doctor->user);
    }

    public function test_prescription_metrics_use_owned_document_dates_and_distinct_rme_patients(): void
    {
        $this->prescription($this->doctor, '2026-10-20', 'final');
        $this->prescription($this->doctor, '2026-10-20', 'final');
        $secondPatient = $this->patient('P2');
        $this->prescription($this->doctor, '2026-10-20', 'final', $secondPatient);
        $this->prescription($this->doctor, '2026-10-14', 'final');
        $this->prescription($this->doctor, '2026-10-20', 'draft');
        $this->prescription($this->doctor, '2026-10-14', 'draft');
        foreach (['2026-10-19', '2026-10-13', '2026-10-21', null] as $date) {
            foreach (['draft', 'final'] as $status) {
                $this->prescription($this->doctor, $date, $status);
            }
        }
        $this->prescription($this->otherDoctor, '2026-10-20', 'final', $this->patient('P3'));
        $this->prescription($this->otherDoctor, '2026-10-20', 'draft');
        $external = new EResep;
        $external->forceFill(['id_eresep' => 'EXTERNAL', 'id_rme' => null, 'id_pasien' => $this->patient->id_pasien, 'source' => 'external', 'external_doctor_name' => $this->doctor->user->name, 'tgl_eresep' => '2026-10-20', 'status_eresep' => 'final'])->save();

        $response = $this->get(route('dokter.ui.dashboard', ['id_dokter' => 'OTHER', 'doctor_id' => 'OTHER']))->assertOk();
        $this->assertSame(['draft' => 1, 'final' => 3, 'patients_today' => 2, 'racikan' => 0], $response->viewData('analytics')['prescriptions']);
        // All parent RMEs are claimed and dated outside the document period.
        $this->assertSame(0, $response->viewData('analytics')['final_rme_count']);
    }

    public function test_racikan_metric_counts_prescriptions_not_groups_items_or_ingredients(): void
    {
        Coa::firstOrCreate(['kode_akun' => '411'], ['nama_akun' => 'Penjualan Obat', 'tipe' => 'pendapatan']);
        $item = Item::create(['id_item' => 'OBT-TEST', 'nama_item' => 'Obat', 'tipe_item' => 'obat', 'harga_default' => 1000, 'stok' => 100, 'kode_akun_pendapatan' => '411']);
        $prescription = $this->prescription($this->doctor, '2026-10-20', 'draft');
        foreach (range(1, 3) as $i) {
            $prescription->items()->create(['id_item' => $item->id_item, 'nama_item_snapshot' => 'Obat', 'qty' => 1]);
        }
        foreach (range(1, 2) as $i) {
            $group = $prescription->racikans()->create(['id_racikan' => 'RAC-'.$i, 'nama_racikan' => 'Racikan '.$i, 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
            foreach (range(1, 2) as $j) {
                $group->ingredients()->create(['id_item' => $item->id_item, 'nama_item_snapshot' => 'Obat', 'qty' => 1]);
            }
        }
        foreach ([[$this->otherDoctor, '2026-10-20'], [$this->doctor, '2026-10-19']] as $i => [$doctor, $date]) {
            $this->prescription($doctor, $date, 'final')->racikans()->create(['id_racikan' => 'EXCLUDED-'.$i, 'nama_racikan' => 'Excluded', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
        }
        $this->prescription($this->doctor, '2026-10-20', 'final');
        $this->assertSame(1, $this->analytics()['prescriptions']['racikan']);
    }

    public function test_weekly_consultations_count_final_visits_only_with_seven_zero_filled_dates(): void
    {
        $this->rme($this->doctor, '2026-10-14');
        $this->rme($this->doctor, '2026-10-20');
        $this->rme($this->doctor, '2026-10-20'); // Same patient, two visits.
        $this->rme($this->doctor, '2026-10-20', 'draft');
        $this->rme($this->doctor, '2026-10-20', 'claimed');
        $this->rme($this->doctor, '2026-10-13');
        $this->rme($this->doctor, '2026-10-21');
        $this->rme($this->otherDoctor, '2026-10-20');
        $analytics = $this->analytics();
        $this->assertSame(['start' => '2026-10-14', 'end' => '2026-10-20'], $analytics['period']);
        $this->assertSame(array_map(fn ($day) => '2026-10-'.$day, range(14, 20)), array_column($analytics['consultations'], 'date'));
        $this->assertSame([1, 0, 0, 0, 0, 0, 2], array_column($analytics['consultations'], 'count'));
        $this->assertSame(3, $analytics['final_rme_count']);
        $this->assertDatabaseCount('visit_registrations', 0); // Legacy/unlinked RMEs still count.
    }

    public function test_diagnoses_are_top_five_by_count_then_code_and_uncoded_records_are_separate(): void
    {
        foreach (['Z99', 'E11.9', 'D50', 'C10', 'B20', 'A09'] as $code) {
            $icd = Icd10Code::create(['code' => $code, 'name' => 'Diagnosis '.$code]);
            foreach (range(1, $code === 'Z99' ? 3 : 2) as $i) {
                $this->rme($this->doctor, '2026-10-20', 'final', $icd->id);
            }
        }
        $this->rme($this->doctor, '2026-10-20'); // Free text must not become a bar.
        $legacy = $this->rme($this->doctor, '2026-10-20');
        $legacy->update(['diagnosis' => 'A09 - Legacy text without FK', 'diagnosis_text' => 'A09']);
        $id = Icd10Code::where('code', 'A09')->value('id');
        $this->rme($this->doctor, '2026-10-20', 'draft', $id);
        $this->rme($this->doctor, '2026-10-20', 'claimed', $id);
        $this->rme($this->doctor, '2026-09-20', 'final', $id);
        $this->rme($this->doctor, '2026-10-21', 'final', $id);
        foreach (range(1, 4) as $i) {
            $this->rme($this->otherDoctor, '2026-10-20', 'final', $id);
        }
        $this->rme($this->doctor, '2026-10-20', 'draft');
        $this->rme($this->doctor, '2026-09-20');
        $this->rme($this->otherDoctor, '2026-10-20');

        $analytics = $this->analytics();
        $this->assertSame(['Z99', 'A09', 'B20', 'C10', 'D50'], array_column($analytics['diagnoses'], 'code'));
        $this->assertSame([3, 2, 2, 2, 2], array_column($analytics['diagnoses'], 'count'));
        $this->assertSame(2, $analytics['uncoded_count']);
        $this->get(route('dokter.ui.dashboard'))->assertOk()->assertDontSee('ICD-10')->assertDontSee('Legacy text without FK');
    }

    public function test_clinical_kpis_match_the_compact_prescription_card_structure(): void
    {
        $schedule = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 1, 'start_time' => '22:00', 'end_time' => '02:00']);
        $registration = app(VisitRegistrationRecordService::class)->create($this->patient, $this->doctor, $schedule, '2026-10-19');
        $registration = app(VisitRegistrationQueueService::class)->checkIn($registration);
        $this->assertSame('arrived', $registration->attendance_status);
        $this->assertSame(Rme::STATUS_DRAFT, $registration->rme->status_rme);
        $this->rme($this->doctor, '2026-10-20', 'claimed');
        $this->rme($this->doctor, '2026-10-20', 'final');
        $this->prescription($this->doctor, '2026-10-20', 'final');
        $response = $this->get(route('dokter.ui.dashboard'))->assertOk();
        $response->assertSee('Pasien hadir dalam sesi praktik aktif')->assertDontSee('RME draft untuk hari ini');
        foreach (['todayQueueCount', 'inProgressCount', 'completedCount', 'finalEResepCount'] as $metric) {
            $this->assertSame(1, $response->viewData($metric));
        }
        $xpath = $this->xpath($response->getContent());
        $cards = $xpath->query('//div[@data-clinical-kpis]/div');
        $this->assertSame(4, $cards->length);
        foreach ($cards as $index => $card) {
            foreach (['p-4', 'rounded-2xl', 'border-slate-200', 'bg-white'] as $class) {
                $this->assertContains($class, explode(' ', $card->getAttribute('class')));
            }
            $color = ['amber', 'blue', 'emerald', 'teal'][$index];
            $badge = ['Antrean', 'Proses', 'Selesai', 'Final'][$index];
            $this->assertSame(1, $xpath->query('.//span[contains(@class,"bg-'.$color.'-100") and text()="'.$badge.'"]', $card)->length);
            $this->assertSame(1, $xpath->query('.//span[contains(@class,"h-9 w-9")]/svg[contains(@class,"h-5 w-5")]', $card)->length);
            $this->assertSame(1, $xpath->query('.//p[@data-clinical-metric and text()="1" and contains(@class,"text-3xl")]', $card)->length);
        }
        $this->assertSame(4, $xpath->query('//section[@data-prescription-analytics]/div/div[contains(@class,"p-4")]')->length);
    }

    public function test_unlinked_draft_rme_does_not_increase_operational_queue_kpi(): void
    {
        $this->get(route('dokter.ui.dashboard'))->assertOk()->assertViewHas('todayQueueCount', 0);
        $rme = $this->rme($this->doctor, '2026-10-20', 'draft');
        $this->assertNull($rme->visitRegistration);
        $this->get(route('dokter.ui.dashboard'))->assertOk()->assertViewHas('todayQueueCount', 0);
        $this->assertSame(0, VisitRegistration::count());
        $this->assertSame(Rme::STATUS_DRAFT, $rme->fresh()->status_rme);
    }

    public function test_zero_state_preserves_existing_sections_and_renders_seven_real_zero_values(): void
    {
        $response = $this->get(route('dokter.ui.dashboard'))->assertOk();
        foreach (['Antrean Hari Ini', 'Dalam Pemeriksaan', 'RME Selesai', 'Final e-Resep', 'Pasien Berikutnya', 'e-Resep Draft', 'e-Resep Final', 'Pasien dengan e-Resep', 'e-Resep Racikan', 'Tren Konsultasi', 'Ringkasan Diagnosis'] as $label) {
            $response->assertSee($label, false);
        }
        $response->assertSee('Belum ada konsultasi selesai untuk periode ini.')
            ->assertSee('Belum ada data diagnosis untuk periode ini.')->assertDontSee('ICD-10');
        $analytics = $response->viewData('analytics');
        $this->assertSame(['draft' => 0, 'final' => 0, 'patients_today' => 0, 'racikan' => 0], $analytics['prescriptions']);
        $this->assertSame(array_fill(0, 7, 0), array_column($analytics['consultations'], 'count'));
        $this->assertSame([], $analytics['diagnoses']);
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(7, $xpath->query('//*[local-name()="svg" and @data-consultation-chart]/*[local-name()="circle"]')->length);
        $this->assertSame(1, $xpath->query('//*[local-name()="polyline"]')->length);
        $this->assertSame(7, $xpath->query('//table[@data-consultation-values]//time')->length);
        $this->assertSame(7, $xpath->query('//table[@data-consultation-values]/tbody/tr/td[text()="0"]')->length);
        $this->assertSame(4, $xpath->query('//p[@data-prescription-metric and text()="0"]')->length);
        $this->assertSame(0, $xpath->query('//ol[@data-diagnosis-bars]')->length);
    }

    public function test_all_uncoded_final_records_show_a_friendly_empty_state_without_exposing_coding(): void
    {
        $this->rme($this->doctor, '2026-10-20');
        $this->get(route('dokter.ui.dashboard'))->assertOk()
            ->assertSee('Belum ada data diagnosis untuk periode ini.')
            ->assertDontSee('ICD-10')
            ->assertDontSee('Belum ada konsultasi selesai untuk periode ini.');
        $this->assertSame(1, $this->analytics()['uncoded_count']);
        $this->assertSame([], $this->analytics()['diagnoses']);
    }

    public function test_one_long_master_name_is_shown_in_full_without_code_and_with_visible_integer_count(): void
    {
        $name = 'Long diagnosis '.str_repeat('descriptive wording ', 10);
        $icd = Icd10Code::create(['code' => 'LONG', 'name' => $name]);
        $this->rme($this->doctor, '2026-10-20', 'final', $icd->id);
        $this->get(route('dokter.ui.dashboard'))->assertOk()->assertSee($name)->assertDontSee('LONG')->assertDontSee('ICD-10')
            ->assertSee('5 diagnosis terbanyak · 30 Hari')
            ->assertSee('break-words', false)->assertSee('width: 100.00%', false);
        $this->assertSame([['id' => $icd->id, 'code' => 'LONG', 'name' => $name, 'count' => 1]], $this->analytics()['diagnoses']);
    }

    public function test_analytics_query_count_is_bounded_and_does_not_grow_per_record(): void
    {
        DB::enableQueryLog();
        $this->analytics();
        $emptyCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        foreach (range(1, 8) as $i) {
            $icd = Icd10Code::create(['code' => 'DX'.$i, 'name' => 'Diagnosis '.$i]);
            $this->rme($this->doctor, '2026-10-20', 'final', $icd->id);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->analytics();
        $this->assertSame($emptyCount, count(DB::getQueryLog()));
        $this->assertSame(6, $emptyCount);
        DB::disableQueryLog();
    }

    public function test_missing_profile_and_cross_doctor_service_access_remain_forbidden(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'dokter', 'status' => 'active']))
            ->get(route('dokter.ui.dashboard'))->assertForbidden();
        $this->actingAs($this->doctor->user);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(DoctorDashboardAnalyticsService::class)->forDoctor($this->otherDoctor);
    }

    public function test_independent_period_filters_have_explicit_bounds_and_safe_defaults(): void
    {
        $diagnosis = Icd10Code::create(['code' => 'PERIOD', 'name' => 'Period diagnosis']);
        foreach (['2025-12-31', '2026-01-01', '2026-09-20', '2026-09-21', '2026-10-13', '2026-10-14', '2026-10-19', '2026-10-20', '2026-10-21'] as $date) {
            $this->rme($this->doctor, $date, 'final', $diagnosis->id);
        }
        $this->rme($this->otherDoctor, '2026-10-20', 'final', $diagnosis->id);
        $this->rme($this->doctor, '2026-10-20', 'draft', $diagnosis->id);
        $expected = ['today' => [1, 1], '7d' => [7, 3], '30d' => [30, 5], 'year' => [10, 7]];
        foreach ($expected as $period => [$points, $total]) {
            $data = $this->get(route('dokter.ui.dashboard', ['consultation_period' => $period, 'diagnosis_period' => $period]))->assertOk()->viewData('analytics');
            $this->assertCount($points, $data['consultations']);
            $this->assertSame($total, $data['final_rme_count']);
            $this->assertSame($total, $data['diagnoses'][0]['count']);
            $dates = array_column($data['consultations'], 'date');
            $sorted = $dates;
            sort($sorted);
            $this->assertSame($sorted, $dates);
        }
        $data = $this->get(route('dokter.ui.dashboard'))->assertOk()->viewData('analytics');
        $this->assertSame('7d', $data['consultation_period']);
        $this->assertSame('30d', $data['diagnosis_period']);
        $this->assertSame(3, $data['final_rme_count']);
        $this->assertSame(5, $data['diagnoses'][0]['count']);
        $independent = $this->get(route('dokter.ui.dashboard', ['consultation_period' => 'today', 'diagnosis_period' => 'year']))->assertOk()->viewData('analytics');
        $this->assertSame(1, $independent['final_rme_count']);
        $this->assertSame(7, $independent['diagnoses'][0]['count']);
        $fallback = $this->get(route('dokter.ui.dashboard', ['consultation_period' => ['bad'], 'diagnosis_period' => 'bad']))->assertOk()->viewData('analytics');
        $this->assertSame('7d', $fallback['consultation_period']);
        $this->assertSame('30d', $fallback['diagnosis_period']);
    }

    private function analytics(): array
    {
        return app(DoctorDashboardAnalyticsService::class)->forDoctor($this->doctor);
    }

    private function doctor(string $id): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['name' => 'Doctor '.$id, 'role' => 'dokter', 'status' => 'active'])->id]);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function rme(Dokter $doctor, string $date, string $status = 'final', ?int $icd = null, ?Pasien $patient = null): Rme
    {
        return Rme::create(['id_rme' => 'RME-'.++$this->sequence, 'id_dokter' => $doctor->id_dokter, 'id_pasien' => ($patient ?? $this->patient)->id_pasien, 'tgl_kunjungan' => $date, 'status_rme' => $status, 'keluhan' => 'Keluhan', 'diagnosis_text' => 'Free text diagnosis', 'icd10_code_id' => $icd]);
    }

    private function prescription(Dokter $doctor, ?string $date, string $status, ?Pasien $patient = null): EResep
    {
        $rme = $this->rme($doctor, '2026-10-01', 'claimed', null, $patient);
        $prescription = new EResep(['id_eresep' => 'RX-'.++$this->sequence, 'id_rme' => $rme->id_rme, 'id_pasien' => $rme->id_pasien, 'tgl_eresep' => $date]);
        $prescription->status_eresep = $status;
        $prescription->save();

        return $prescription;
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }
}
