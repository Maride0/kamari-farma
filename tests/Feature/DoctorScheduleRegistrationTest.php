<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorScheduleRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-14 09:00:00', 'Asia/Jakarta'));
    }

    public static function boundaries(): array
    {
        return [
            ['2026-09-14 07:59:59', 1, '08:00', '12:00', false],
            ['2026-09-14 08:00:00', 1, '08:00', '12:00', true],
            ['2026-09-14 11:59:59', 1, '08:00', '12:00', true],
            ['2026-09-14 12:00:00', 1, '08:00', '12:00', false],
            ['2026-09-14 21:59:59', 1, '22:00', '08:00', false],
            ['2026-09-14 22:00:00', 1, '22:00', '08:00', true],
            ['2026-09-14 23:59:59', 1, '22:00', '08:00', true],
            ['2026-09-15 00:00:00', 1, '22:00', '08:00', true],
            ['2026-09-15 02:00:00', 1, '22:00', '08:00', true],
            ['2026-09-15 07:59:59', 1, '22:00', '08:00', true],
            ['2026-09-15 08:00:00', 1, '22:00', '08:00', false],
            ['2026-09-14 02:00:00', 7, '22:00', '08:00', true],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_normal_and_overnight_boundaries(string $time, int $day, string $start, string $end, bool $expected): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor, $day, $start, $end);
        $this->travelTo(CarbonImmutable::parse($time, config('app.timezone')));
        $this->assertSame($expected, app(DoctorScheduleService::class)->currentInterval($doctor) !== null);
    }

    public static function invalidIntervals(): array
    {
        return [
            [1, '08:00', '12:00'], // Duplicate.
            [1, '07:00', '09:00'],
            [1, '09:00', '10:00'],
            [1, '11:00', '13:00'],
            [1, '07:00', '13:00'],
            [7, '22:00', '09:00'], // Previous Sunday spills into Monday.
            [1, '08:00', '08:00'],
            [0, '14:00', '15:00'],
            [8, '14:00', '15:00'],
            [1, '24:00', '15:00'],
            [1, '9am', '15:00'],
            [1, '14:00', '12:99'],
        ];
    }

    #[DataProvider('invalidIntervals')]
    public function test_admin_rejects_invalid_duplicate_and_overlapping_intervals($day, string $start, string $end): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor);
        $this->actingAs($this->user('admin'))->from(route('admin.dokter.schedules.index', $doctor))
            ->post(route('admin.dokter.schedules.store', $doctor), ['weekday' => $day, 'start_time' => $start, 'end_time' => $end])
            ->assertSessionHasErrors();
        $this->assertDatabaseCount('doctor_practice_schedules', 1);
    }

    public function test_overnight_overlap_with_following_day_is_rejected_and_adjacency_is_allowed(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor, 1, '22:00', '08:00');
        $this->actingAs($this->user('admin'))->post(route('admin.dokter.schedules.store', $doctor), [
            'weekday' => 2, 'start_time' => '07:00', 'end_time' => '09:00',
        ])->assertSessionHasErrors('schedule');
        $this->schedule($doctor, 2, '08:00', '10:00');
        $this->travelTo(CarbonImmutable::parse('2026-09-15 08:00:00', 'Asia/Jakarta'));
        $current = app(DoctorScheduleService::class)->currentInterval($doctor);
        $this->assertSame('08:00', $current['start']->format('H:i'));
        $this->assertSame('10:00', $current['end']->format('H:i'));
    }

    public function test_multiple_intervals_and_different_doctors_can_share_practice_hours(): void
    {
        $doctor = $this->doctor();
        $other = $this->doctor();
        $this->schedule($doctor);
        $this->schedule($doctor, 1, '14:00', '17:00');
        $this->schedule($other);
        $this->assertDatabaseCount('doctor_practice_schedules', 3);
        $this->travelTo(CarbonImmutable::parse('2026-09-14 13:00', 'Asia/Jakarta'));
        $this->assertNull(app(DoctorScheduleService::class)->currentInterval($doctor));
        $this->travelTo(CarbonImmutable::parse('2026-09-14 14:00', 'Asia/Jakarta'));
        $this->assertNotNull(app(DoctorScheduleService::class)->currentInterval($doctor));
    }

    public function test_admin_can_view_edit_remove_and_cannot_edit_another_doctors_interval(): void
    {
        $doctor = $this->doctor();
        $other = $this->doctor();
        $schedule = $this->schedule($doctor, 1, '22:00', '08:00');
        $this->actingAs($this->user('admin'))->get(route('admin.dokter.schedules.index', $doctor))
            ->assertOk()->assertSee('Jadwal berulang setiap minggu.')->assertSee('22:00–08:00');
        $this->get(route('admin.dokter.edit', $doctor))->assertOk()->assertSee('Kelola Jadwal Praktik')->assertDontSee('Catatan Jadwal Lama');
        $this->put(route('admin.dokter.schedules.update', [$other, $schedule->id]), [
            'weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00',
        ])->assertNotFound();
        $this->put(route('admin.dokter.schedules.update', [$doctor, $schedule->id]), [
            'weekday' => 2, 'start_time' => '09:00', 'end_time' => '12:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, $schedule->refresh()->weekday);
        $this->delete(route('admin.dokter.schedules.destroy', [$doctor, $schedule->id]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('doctor_practice_schedules', 0);
    }

    public function test_admin_schedule_overview_is_separate_from_doctor_master_data(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor, 1, '08:00', '12:00');

        $this->actingAs($this->user('admin'))
            ->get(route('admin.schedules.index'))
            ->assertOk()
            ->assertSee('Jadwal Praktik')
            ->assertSee('08:00–12:00')
            ->assertSee('Kelola')
            ->assertDontSee('Setiap hari 24 jam (teks lama)');

        $this->get(route('admin.dokter.index'))
            ->assertOk()
            ->assertSee('ID Dokter')
            ->assertDontSee('Setiap hari 24 jam (teks lama)');
    }

    public function test_standalone_schedule_form_creates_multiple_intervals_for_one_doctor(): void
    {
        $doctor = $this->doctor();

        $this->actingAs($this->user('admin'))
            ->get(route('admin.schedules.create'))
            ->assertOk()
            ->assertSee('Tambah Jadwal')
            ->assertSee('Senin')
            ->assertSee('Minggu');

        $this->post(route('admin.schedules.store'), [
            'id_dokter' => $doctor->id_dokter,
            'schedules' => [
                1 => [
                    ['start_time' => '08:00', 'end_time' => '12:00'],
                    ['start_time' => '16:00', 'end_time' => '20:00'],
                ],
            ],
        ])->assertRedirect(route('admin.schedules.index'));

        $this->assertDatabaseCount('doctor_practice_schedules', 2);
        $this->assertDatabaseHas('doctor_practice_schedules', ['id_dokter' => $doctor->id_dokter, 'weekday' => 1, 'start_time' => '16:00']);
    }

    public function test_standalone_schedule_form_displays_existing_intervals_without_submitting_them(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor, 1, '10:00', '15:00');

        $response = $this->actingAs($this->user('admin'))
            ->get(route('admin.schedules.create', ['dokter' => $doctor->id_dokter]))
            ->assertOk()
            ->assertSee('Jadwal saat ini')
            ->assertSee('10:00–15:00')
            ->assertSee('Belum ada jadwal')
            ->assertSee('Kelola Jadwal');

        $xpath = $this->xpath($response->getContent());
        $this->assertCount(0, $xpath->query('//input[@value="10:00"]'));
    }

    public function test_standalone_schedule_form_adds_without_replacing_existing_and_rejects_overlap(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor, 1, '10:00', '15:00');

        $this->actingAs($this->user('admin'))
            ->post(route('admin.schedules.store'), [
                'id_dokter' => $doctor->id_dokter,
                'schedules' => [1 => [['start_time' => '16:00', 'end_time' => '18:00']]],
            ])
            ->assertRedirect(route('admin.schedules.index'));

        $this->assertDatabaseCount('doctor_practice_schedules', 2);
        $this->assertDatabaseHas('doctor_practice_schedules', [
            'id_dokter' => $doctor->id_dokter, 'weekday' => 1, 'start_time' => '10:00', 'end_time' => '15:00',
        ]);

        $this->post(route('admin.schedules.store'), [
            'id_dokter' => $doctor->id_dokter,
            'schedules' => [1 => [['start_time' => '14:00', 'end_time' => '16:00']]],
        ])->assertSessionHasErrors('schedule');
        $this->assertDatabaseCount('doctor_practice_schedules', 2);
    }

    public function test_editing_an_interval_revalidates_overlaps_and_preserves_the_original_on_failure(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor);
        $schedule = $this->schedule($doctor, 1, '14:00', '16:00');
        $this->actingAs($this->user('admin'))->put(route('admin.dokter.schedules.update', [$doctor, $schedule->id]), [
            'weekday' => 1, 'start_time' => '11:00', 'end_time' => '15:00',
        ])->assertSessionHasErrors('schedule');
        $this->assertSame('14:00', substr($schedule->refresh()->start_time, 0, 5));
    }

    public function test_cashier_sees_today_and_weekly_schedule_read_only_and_only_on_duty_doctors_in_dropdown(): void
    {
        $onDuty = $this->doctor();
        $this->schedule($onDuty);
        $this->schedule($onDuty, 1, '14:00', '16:00');
        $inactive = $this->doctor('inactive');
        $this->schedule($inactive);
        $later = $this->doctor();
        $this->schedule($later, 1, '14:00', '16:00');
        $ended = $this->doctor();
        $this->schedule($ended, 1, '06:00', '08:00');
        $overnight = $this->doctor();
        $this->schedule($overnight, 7, '22:00', '02:00');
        $legacy = $this->doctor();
        $response = $this->actingAs($this->user('kasir'))->get(route('kasir.pendaftaran.index'))
            ->assertOk()->assertSee('Jadwal Dokter Hari Ini')->assertSee('Lihat Jadwal Lengkap')
            ->assertSee('Jadwal Lengkap Dokter')->assertSee('Senin')->assertSee('Minggu')
            ->assertSee('Sedang Praktik')->assertSee('Belum Praktik')->assertSee('Selesai')->assertSee('Tidak Praktik')
            ->assertSee('08:00–12:00')->assertSee('22:00–02:00 (+1 hari)')
            ->assertSee('Antrean')->assertDontSee('Simpan Interval')->assertDontSee('Kunjungan hari ini (draft)');
        $xpath = $this->xpath($response->getContent());
        $options = $xpath->query('//select[@name="id_dokter"]/option[@value!=""]');
        $this->assertCount(1, $options);
        $this->assertSame($onDuty->id_dokter, $options->item(0)->getAttribute('value'));
        $this->assertStringNotContainsString('—', $options->item(0)->textContent);
        $this->assertStringContainsString('Jam praktik hari ini:', $response->getContent());
        $this->assertStringContainsString('08:00–12:00', $response->getContent());
        $this->assertCount(0, $xpath->query('//input[@name="tgl_kunjungan" or @name="registered_at"]'));
        $schedule = $onDuty->practiceSchedules()->first();
        $this->get(route('admin.dokter.schedules.index', $onDuty))->assertForbidden();
        $this->post(route('admin.dokter.schedules.store', $onDuty), [])->assertForbidden();
        $this->put(route('admin.dokter.schedules.update', [$onDuty, $schedule->id]), [])->assertForbidden();
        $this->delete(route('admin.dokter.schedules.destroy', [$onDuty, $schedule->id]))->assertForbidden();
    }

    public function test_no_on_duty_doctor_disables_registration_and_legacy_text_does_not_bypass_validation(): void
    {
        $doctor = $this->doctor();
        $response = $this->actingAs($this->user('kasir'))->get(route('kasir.pendaftaran.index'))
            ->assertOk()->assertSee('Tidak ada dokter yang sedang praktik');
        $xpath = $this->xpath($response->getContent());
        $this->assertCount(1, $xpath->query('//select[@name="id_dokter" and @disabled]'));
        $this->assertCount(0, $xpath->query('//select[@name="id_dokter"]/option[@value!=""]'));
        $this->assertCount(1, $xpath->query('//button[@type="submit" and @disabled]'));
        $this->register($doctor)->assertSessionHasErrors('id_dokter');
        $this->assertDatabaseCount('rmes', 0);
    }

    public function test_registration_rechecks_end_time_after_page_opened(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor);
        $this->actingAs($this->user('kasir'))->get(route('kasir.pendaftaran.index'))->assertOk()->assertSee('Sedang Praktik');
        $this->travelTo(CarbonImmutable::parse('2026-09-14 12:00', 'Asia/Jakarta'));
        $this->register($doctor)->assertSessionHasErrors('id_dokter');
        $this->assertDatabaseCount('rmes', 0);
    }

    public function test_registration_rechecks_schedule_removal_and_doctor_deactivation(): void
    {
        $doctor = $this->doctor();
        $schedule = $this->schedule($doctor);
        $this->actingAs($this->user('kasir'))->get(route('kasir.pendaftaran.index'))->assertOk();
        app(DoctorScheduleService::class)->remove($doctor, $schedule->id);
        $this->register($doctor)->assertSessionHasErrors('id_dokter');
        $this->schedule($doctor);
        $doctor->user->update(['status' => 'inactive']);
        $this->register($doctor)->assertSessionHasErrors('id_dokter');
        $this->assertDatabaseCount('rmes', 0);
    }

    public function test_actual_registration_uses_jakarta_date_across_utc_midnight_and_ignores_client_time(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor, 7, '22:00', '08:00');
        $this->travelTo(CarbonImmutable::parse('2026-09-13 19:34:56', 'UTC'));
        $this->actingAs($this->user('kasir'));
        $this->register($doctor, null, [
            'registered_at' => '2000-01-01 12:00:00', 'tgl_kunjungan' => '2000-01-01', 'tanggal_kunjungan' => '2000-01-01',
        ])->assertSessionHasNoErrors();
        $rme = Rme::firstOrFail();
        $this->assertSame('2026-09-14 02:34:56', $rme->registered_at->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Jakarta', $rme->registered_at->timezoneName);
        $this->assertTrue($rme->registered_at->equalTo(CarbonImmutable::parse('2026-09-13 19:34:56', 'UTC')));
        $this->assertSame('2026-09-14', $rme->tgl_kunjungan->toDateString());
        $this->get(route('kasir.antrean.index'))->assertOk()->assertSee('13-09-2026')->assertSee('22:00');
        $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $rme))->assertOk()->assertSee('02:34:56 Asia/Jakarta');
    }

    public function test_schedule_and_registration_follow_configured_timezone_not_hardcoded_jakarta(): void
    {
        config(['app.timezone' => 'UTC']);
        $doctor = $this->doctor();
        $this->schedule($doctor, 7, '19:00', '20:00');
        $this->travelTo(CarbonImmutable::parse('2026-09-13 19:34:56', 'UTC'));
        $this->actingAs($this->user('kasir'));
        $this->register($doctor)->assertSessionHasNoErrors();
        $rme = Rme::firstOrFail();
        $this->assertSame('2026-09-13 19:34:56', $rme->registered_at->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $rme->registered_at->timezoneName);
        $this->assertSame('2026-09-13', $rme->tgl_kunjungan->toDateString());
    }

    public function test_queue_registrations_allow_multiple_patients_and_same_patient_with_different_doctors(): void
    {
        $doctor = $this->doctor();
        $other = $this->doctor();
        $this->schedule($doctor);
        $this->schedule($other);
        $patient = $this->patient();
        $this->actingAs($this->user('kasir'));
        $this->register($doctor, $patient)->assertSessionHasNoErrors();
        $this->register($doctor)->assertSessionHasNoErrors();
        $this->register($other, $patient)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('rmes', 3);
        $this->assertSame(3, Rme::distinct()->count('id_rme'));
        $this->assertSame(2, Rme::where('id_pasien', $patient->id_pasien)->count());
    }

    public function test_cashier_draft_queue_is_ordered_by_registration_time_then_rme_id(): void
    {
        $doctor = $this->doctor();
        $this->schedule($doctor);
        $cashier = $this->user('kasir');

        $this->travelTo(CarbonImmutable::parse('2026-09-14 09:01:00', 'Asia/Jakarta'));
        $this->actingAs($cashier);
        $this->register($doctor)->assertSessionHasNoErrors();
        $earlier = Rme::latest('registered_at')->firstOrFail();

        $this->travelTo(CarbonImmutable::parse('2026-09-14 09:02:00', 'Asia/Jakarta'));
        $this->register($doctor)->assertSessionHasNoErrors();
        $later = Rme::latest('registered_at')->firstOrFail();

        $response = $this->get(route('kasir.antrean.index'))->assertOk();
        $content = $response->getContent();
        $earlierRegistration = VisitRegistration::where('id_rme', $earlier->id_rme)->firstOrFail();
        $laterRegistration = VisitRegistration::where('id_rme', $later->id_rme)->firstOrFail();
        $this->assertLessThan(strpos($content, 'data-registration-id="'.$laterRegistration->id_registrasi.'"'), strpos($content, 'data-registration-id="'.$earlierRegistration->id_registrasi.'"'));

        $sameTime = CarbonImmutable::parse('2026-09-14 09:03:00', 'Asia/Jakarta');
        $this->travelTo($sameTime);
        $existingIds = Rme::pluck('id_rme')->all();
        $this->register($doctor)->assertSessionHasNoErrors();
        $sameFirst = Rme::whereNotIn('id_rme', $existingIds)->firstOrFail();
        $existingIds[] = $sameFirst->id_rme;
        $this->register($doctor)->assertSessionHasNoErrors();
        $sameSecond = Rme::whereNotIn('id_rme', $existingIds)->firstOrFail();
        $content = $this->get(route('kasir.antrean.index'))->getContent();
        $firstRegistration = VisitRegistration::where('id_rme', $sameFirst->id_rme)->firstOrFail();
        $secondRegistration = VisitRegistration::where('id_rme', $sameSecond->id_rme)->firstOrFail();
        $this->assertLessThan(strpos($content, 'data-registration-id="'.$secondRegistration->id_registrasi.'"'), strpos($content, 'data-registration-id="'.$firstRegistration->id_registrasi.'"'));
    }

    public function test_doctor_created_visit_requires_own_on_duty_identity_and_uses_actual_time(): void
    {
        $doctor = $this->doctor();
        $other = $this->doctor();
        $patient = $this->patient();
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.store-from-pasien'), [
            'pasien_id' => $patient->id_pasien,
        ])->assertSessionHasErrors('id_dokter');
        $this->assertDatabaseCount('rmes', 0);
        $this->schedule($doctor);
        $this->post(route('dokter.ui.eresep.store-from-pasien'), [
            'pasien_id' => $patient->id_pasien, 'id_dokter' => $other->id_dokter,
        ])->assertSessionHasErrors('id_dokter');
        $this->assertDatabaseCount('rmes', 0);
        $this->post(route('dokter.ui.eresep.store-from-pasien'), [
            'pasien_id' => $patient->id_pasien, 'registered_at' => '2000-01-01', 'tgl_kunjungan' => '2000-01-01',
        ])->assertSessionHasNoErrors();
        $rme = Rme::firstOrFail();
        $this->assertSame($doctor->id_dokter, $rme->id_dokter);
        $this->assertSame(Rme::STATUS_DRAFT, $rme->status_rme);
        $this->assertNull($rme->visitRegistration->started_at);
        $this->assertSame('2026-09-14 09:00:00', $rme->registered_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-14', $rme->tgl_kunjungan->toDateString());
        $this->assertDatabaseHas('e_reseps', ['id_rme' => $rme->id_rme]);
    }

    public function test_schedule_changes_do_not_rewrite_registration_and_time_updates_are_rejected(): void
    {
        $doctor = $this->doctor();
        $schedule = $this->schedule($doctor);
        $this->actingAs($this->user('kasir'));
        $this->register($doctor)->assertSessionHasNoErrors();
        $rme = Rme::firstOrFail();
        $before = $rme->getAttributes();
        app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => '10:00', 'end_time' => '12:00'], $schedule->id);
        $this->assertSame($before, $rme->refresh()->getAttributes());
        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), [
            'registered_at' => '2000-01-01', 'tgl_kunjungan' => '2000-01-01',
        ])->assertSessionHasErrors(['registered_at', 'tgl_kunjungan']);
        $this->assertSame($before, $rme->refresh()->getAttributes());
        try {
            $rme->registered_at = now()->subDay();
            $rme->save();
            $this->fail('Registration timestamp is immutable.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('registered_at', $e->errors());
        }
        $this->assertSame($before, $rme->refresh()->getAttributes());
    }

    public function test_registered_schedule_and_historical_doctor_cannot_be_deleted(): void
    {
        $doctor = $this->doctor();
        $schedule = $this->schedule($doctor);
        $this->actingAs($this->user('kasir'));
        $this->register($doctor)->assertSessionHasNoErrors();
        $this->actingAs($this->user('admin'))->delete(route('admin.dokter.destroy', $doctor))->assertSessionHasErrors('dokter');
        try {
            app(DoctorScheduleService::class)->remove($doctor, $schedule->id);
            $this->fail('Registered schedule was deleted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('schedule', $exception->errors());
        }
        $this->delete(route('admin.dokter.destroy', $doctor))->assertSessionHasErrors('dokter');
        $this->assertDatabaseHas('doctor_practice_schedules', ['id' => $schedule->id]);
        $this->assertDatabaseHas('dokters', ['id_dokter' => $doctor->id_dokter]);
        $this->assertDatabaseHas('rmes', ['id_dokter' => $doctor->id_dokter]);
    }

    public function test_additive_registered_at_migration_preserves_legacy_records_and_views(): void
    {
        $doctor = $this->doctor();
        $patient = $this->patient();
        $migration = require database_path('migrations/2026_09_17_000100_add_registered_at_to_rmes_table.php');
        $migration->down();
        DB::table('rmes')->insert(['id_rme' => 'LEGACY', 'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => '2026-09-14', 'status_rme' => 'draft']);
        $migration->up();
        $this->assertNull(Rme::findOrFail('LEGACY')->registered_at);
        $this->assertSame('Setiap hari 24 jam (teks lama)', $doctor->refresh()->jadwal_praktek);
        $this->actingAs($this->user('kasir'))->get(route('kasir.pendaftaran.index'))
            ->assertOk()->assertDontSee('jam tidak tercatat');
        $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', 'LEGACY'))
            ->assertOk()->assertSee('Jam pendaftaran tidak tercatat');
    }

    public function test_registered_visit_preserves_time_through_claim_finalization_and_identity_lock(): void
    {
        $doctor = $this->doctor();
        $other = $this->doctor();
        $this->schedule($doctor);
        $this->actingAs($this->user('kasir'));
        $this->register($doctor)->assertSessionHasNoErrors();
        $rme = Rme::firstOrFail();
        $registeredAt = $rme->registered_at;
        $this->actingAs($other->user)->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasErrors();
        app(\App\Services\VisitRegistrationQueueService::class)->call($rme->visitRegistration);
        $this->actingAs($doctor->user)->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasNoErrors();
        $this->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Demam', 'diagnosis' => 'Diagnosis'])
            ->assertSessionHasNoErrors();
        $this->post(route('dokter.ui.rme.finalize', $rme))->assertSessionHasNoErrors();
        $this->assertSame(Rme::STATUS_FINAL, $rme->refresh()->status_rme);
        $this->assertSame($doctor->id_dokter, $rme->id_dokter);
        $this->assertTrue($registeredAt->equalTo($rme->registered_at));
        $this->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Changed'])->assertSessionHasErrors();
        $this->assertSame('Demam', $rme->refresh()->keluhan);
    }

    public function test_wrong_doctor_requires_draft_cancellation_and_a_separate_registration(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor();
        $other = $this->doctor();
        $this->schedule($doctor);
        $this->schedule($other);
        $patient = $this->patient();
        $this->actingAs($cashier);
        $this->register($doctor, $patient)->assertSessionHasNoErrors();
        $first = Rme::firstOrFail();
        try {
            $first->update(['id_dokter' => $other->id_dokter]);
            $this->fail('Registered doctor cannot be replaced.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('id_dokter', $exception->errors());
        }
        $this->post(route('kasir.pendaftaran.cancel', $first))->assertSessionHasNoErrors();
        $this->register($other, $patient)->assertSessionHasNoErrors();
        $replacement = Rme::firstOrFail();
        $this->assertNotSame($first->id_rme, $replacement->id_rme);
        $this->assertSame($other->id_dokter, $replacement->id_dokter);
        $this->assertNotNull($replacement->registered_at);
    }

    private function doctor(string $status = 'active'): Dokter
    {
        $user = $this->user('dokter', $status);

        return Dokter::create(['id_dokter' => 'DR-'.$user->id, 'user_id' => $user->id,
            'spesialisasi' => 'umum', 'jadwal_praktek' => 'Setiap hari 24 jam (teks lama)']);
    }

    private function schedule(Dokter $doctor, int $day = 1, string $start = '08:00', string $end = '12:00')
    {
        return app(DoctorScheduleService::class)->save($doctor, ['weekday' => $day, 'start_time' => $start, 'end_time' => $end]);
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create(compact('role', 'status'));
    }

    private function patient(): Pasien
    {
        $id = 'P-'.(Pasien::count() + 1);

        return Pasien::create(['id_pasien' => $id, 'no_rm' => $id, 'nama_pasien' => $id,
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    private function register(Dokter $doctor, ?Pasien $patient = null, array $extra = [])
    {
        return $this->post(route('kasir.pendaftaran.store'), $extra + [
            'id_pasien' => ($patient ?? $this->patient())->id_pasien, 'id_dokter' => $doctor->id_dokter,
        ]);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);

        return new \DOMXPath($dom);
    }
}
