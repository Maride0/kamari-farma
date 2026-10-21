<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InitialComplaintWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Dokter $doctor;

    private Pasien $patient;

    private int $scheduleId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-19 10:00:00', 'Asia/Jakarta'));
        $this->cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $this->doctor = Dokter::create(['id_dokter' => 'DR-INTAKE', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $this->scheduleId = app(DoctorScheduleService::class)->save($this->doctor, ['weekday' => 1, 'start_time' => '08:00', 'end_time' => '12:00'])->id;
        $this->patient = Pasien::create(['id_pasien' => 'P-INTAKE', 'nama_pasien' => 'Pasien Intake', 'no_rm' => 'RM-INTAKE', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
    }

    public function test_migration_adds_nullable_bounded_column_without_backfilling_legacy_complaints(): void
    {
        $this->walkIn();
        $registration = VisitRegistration::sole();
        $rme = $registration->rme;
        $rme->update(['keluhan' => 'Legacy clinical text', 'status_rme' => Rme::STATUS_FINAL]);
        $before = DB::table('rmes')->get()->toJson();
        $migration = require database_path('migrations/2026_10_18_010000_add_keluhan_awal_to_visit_registrations_table.php');
        $migration->down();
        $migration->up(); // test database only; existing registration must remain null
        $column = collect(Schema::getColumns('visit_registrations'))->firstWhere('name', 'keluhan_awal');
        $this->assertTrue($column['nullable']);
        $this->assertNull($registration->fresh()->keluhan_awal);
        $this->assertSame($before, DB::table('rmes')->get()->toJson());
    }

    #[DataProvider('registrationModes')]
    public function test_both_modes_store_intake_only_and_never_accept_cashier_clinical_payload(string $mode): void
    {
        $this->create($mode, ['keluhan_awal' => 'Demam sejak pagi', 'keluhan' => 'Must not become Subjective']);
        $registration = VisitRegistration::sole();
        $this->assertSame('Demam sejak pagi', $registration->keluhan_awal);
        if ($mode === 'reservation') {
            $this->assertNull($registration->id_rme);
            $this->assertDatabaseCount('rmes', 0);
            $this->checkIn($registration);
        }
        $this->assertNull($registration->refresh()->rme->keluhan);
    }

    public static function registrationModes(): array
    {
        return [['walk_in'], ['reservation']];
    }

    #[DataProvider('registrationModes')]
    public function test_both_modes_work_without_intake(string $mode): void
    {
        $this->create($mode);
        $registration = VisitRegistration::sole();
        $this->assertNull($registration->keluhan_awal);
        if ($mode === 'reservation') {
            $this->checkIn($registration);
        }
        $this->assertNull($registration->refresh()->rme->keluhan);
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.rme.show', $registration->rme))
            ->assertOk()->assertDontSee('data-initial-complaint', false);
    }

    #[DataProvider('invalidInputs')]
    public function test_cashier_intake_validation_is_nullable_string_max_255(string $mode, mixed $value): void
    {
        $this->actingAs($this->cashier)->post($this->url($mode), $this->payload($mode) + ['keluhan_awal' => $value])
            ->assertSessionHasErrors('keluhan_awal');
        $this->assertDatabaseCount('visit_registrations', 0);
        $this->assertDatabaseCount('rmes', 0);
    }

    public static function invalidInputs(): array
    {
        return [['walk_in', str_repeat('a', 256)], ['reservation', str_repeat('a', 256)], ['walk_in', ['array']], ['reservation', ['array']]];
    }

    public function test_boundary_length_and_direct_registration_service_use_registration_storage_only(): void
    {
        $rme = app(VisitRegistrationService::class)->register($this->cashier, $this->patient->id_pasien, $this->doctor->id_dokter, str_repeat('a', 255));
        $this->assertNull($rme->keluhan);
        $this->assertSame(str_repeat('a', 255), $rme->visitRegistration->keluhan_awal);
    }

    public function test_repeated_check_in_preserves_intake_and_existing_clinical_complaint(): void
    {
        $this->create('reservation', ['keluhan_awal' => 'Intake reservation']);
        $registration = VisitRegistration::sole();
        $this->checkIn($registration);
        $rme = $registration->refresh()->rme;
        $this->assertNull($rme->keluhan);
        $rme->update(['keluhan' => 'Clinical independently recorded']);
        $checkedInAt = $registration->checked_in_at->toDateTimeString();
        $this->travel(10)->minutes();
        $this->checkIn($registration);
        $this->assertDatabaseCount('rmes', 1);
        $this->assertSame($rme->id_rme, $registration->refresh()->id_rme);
        $this->assertSame($checkedInAt, $registration->checked_in_at->toDateTimeString());
        $this->assertSame('Intake reservation', $registration->keluhan_awal);
        $this->assertSame('Clinical independently recorded', $rme->fresh()->keluhan);
    }

    public function test_doctor_displays_read_only_intake_and_independently_updates_subjective_without_intake_write_access(): void
    {
        $this->walkIn(['keluhan_awal' => 'Intake <script>text</script>']);
        $registration = VisitRegistration::sole();
        $rme = $registration->rme;
        $html = $this->actingAs($this->doctor->user)->get(route('dokter.ui.rme.show', $rme))->assertOk()->getContent();
        $this->assertStringContainsString('Keluhan Awal dari Pendaftaran', $html);
        $this->assertStringContainsString('Intake &lt;script&gt;text&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('name="keluhan_awal"', $html);
        $this->assertLessThan(strpos($html, 'id="rme-draft-form"'), strpos($html, 'data-initial-complaint'));
        app(\App\Services\VisitRegistrationQueueService::class)->call($rme->visitRegistration);
        $this->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasNoErrors();
        $this->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Doctor Subjective', 'keluhan_awal' => 'Tampered'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Doctor Subjective', $rme->fresh()->keluhan);
        $this->assertSame('Intake <script>text</script>', $registration->fresh()->keluhan_awal);
        // Existing explicit-null/preserve semantics remain unchanged.
        $this->put(route('dokter.ui.rme.update', $rme), ['keluhan' => null])->assertSessionHasNoErrors();
        $this->assertSame('Doctor Subjective', $rme->fresh()->keluhan);
        $this->post(route('dokter.ui.rme.finalize', $rme), ['keluhan' => 'Doctor final Subjective', 'diagnosis' => 'Diagnosis', 'keluhan_awal' => 'Tampered final'])
            ->assertSessionHasNoErrors();
        $this->assertSame(Rme::STATUS_FINAL, $rme->fresh()->status_rme);
        $this->assertSame('Doctor final Subjective', $rme->fresh()->keluhan);
        $this->assertSame('Intake <script>text</script>', $registration->fresh()->keluhan_awal);
    }

    public function test_initial_complaint_does_not_satisfy_clinical_finalization(): void
    {
        $this->walkIn(['keluhan_awal' => 'Nonempty intake']);
        $rme = Rme::sole();
        app(\App\Services\VisitRegistrationQueueService::class)->call($rme->visitRegistration);
        $this->actingAs($this->doctor->user)->post(route('dokter.ui.rme.claim', $rme))->assertSessionHasNoErrors();
        $this->post(route('dokter.ui.rme.finalize', $rme), ['diagnosis' => 'Diagnosis', 'keluhan_awal' => 'Still only intake'])
            ->assertSessionHasErrors('rme');
        $this->assertNull($rme->fresh()->keluhan);
        $this->assertSame(Rme::STATUS_CLAIMED, $rme->fresh()->status_rme);
    }

    public function test_history_uses_clinical_subjective_not_intake_and_legacy_current_rme_without_registration_works(): void
    {
        $this->walkIn(['keluhan_awal' => 'INTAKE NOT HISTORICAL SOAP']);
        $previous = Rme::sole();
        $previous->update(['keluhan' => 'Historical clinical Subjective', 'diagnosis' => 'Diagnosis', 'status_rme' => Rme::STATUS_FINAL]);
        $before = $previous->getRawOriginal();
        $current = Rme::create(['id_rme' => 'RME-LEGACY', 'id_pasien' => $this->patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => '2026-10-20', 'status_rme' => Rme::STATUS_CLAIMED,
            'keluhan' => 'Existing active clinical text']);
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.rme.show', $current))->assertOk()
            ->assertSee('Historical clinical Subjective')->assertSee('Existing active clinical text')
            ->assertDontSee('INTAKE NOT HISTORICAL SOAP')->assertDontSee('data-initial-complaint', false);
        $this->assertSame($before, $previous->fresh()->getRawOriginal());
        $this->assertSame('Existing active clinical text', $current->fresh()->keluhan);
    }

    public function test_unrelated_doctor_cannot_view_or_modify_active_complaints(): void
    {
        $this->walkIn(['keluhan_awal' => 'Private intake']);
        $rme = Rme::sole();
        app(\App\Services\VisitRegistrationQueueService::class)->call($rme->visitRegistration);
        $this->actingAs($this->doctor->user)->post(route('dokter.ui.rme.claim', $rme));
        $other = User::factory()->create(['role' => 'dokter', 'status' => 'active']);
        Dokter::create(['id_dokter' => 'DR-OTHER', 'user_id' => $other->id]);
        $this->actingAs($other)->get(route('dokter.ui.rme.show', $rme))->assertForbidden();
        $this->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Tamper clinical', 'keluhan_awal' => 'Tamper intake'])->assertSessionHasErrors('rme');
        $this->assertNull($rme->fresh()->keluhan);
        $this->assertSame('Private intake', $rme->visitRegistration->keluhan_awal);
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_registration_capture_does_not_create_new_doctor_or_admin_write_paths(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']))
            ->post($this->url('walk_in'), $this->payload('walk_in') + ['keluhan_awal' => 'Not allowed'])->assertForbidden();
        $this->post($this->url('reservation'), $this->payload('reservation') + ['keluhan_awal' => 'Not allowed'])->assertForbidden();
        $this->assertDatabaseCount('visit_registrations', 0);
    }

    public static function unauthorizedRoles(): array
    {
        return [['dokter'], ['admin']];
    }

    public function test_cashier_forms_both_capture_only_intake_and_keep_validation_errors(): void
    {
        $this->actingAs($this->cashier)->get(route('kasir.pendaftaran.index'))->assertOk()
            ->assertSee('Keluhan Awal / Alasan Kunjungan (opsional)')->assertDontSee('name="keluhan"', false);
        $this->assertSame(2, substr_count($this->get(route('kasir.pendaftaran.index'))->getContent(), 'name="keluhan_awal"'));
        $this->from(route('kasir.pendaftaran.index'))->post($this->url('reservation'), $this->payload('reservation') + ['keluhan_awal' => str_repeat('x', 256)])
            ->assertSessionHasErrors('keluhan_awal')->assertSessionHasInput('keluhan_awal');
    }

    public function test_mariadb_migration_compiles_to_one_nullable_varchar_without_data_rewrites(): void
    {
        $connection = new class(fn () => throw new \RuntimeException('Live database forbidden'), 'compilation_only', '', ['driver' => 'mysql']) extends \Illuminate\Database\MySqlConnection
        {
            public function isMaria()
            {
                return true;
            }

            public function getServerVersion(): string
            {
                return '10.4.28';
            }
        };
        $original = Schema::getFacadeRoot();
        Schema::swap($connection->getSchemaBuilder());
        try {
            $queries = $connection->pretend(function () {
                $migration = require database_path('migrations/2026_10_18_010000_add_keluhan_awal_to_visit_registrations_table.php');
                $migration->up();
                $migration->down();
            });
        } finally {
            Schema::swap($original);
        }
        $this->assertCount(2, $queries);
        $this->assertStringContainsString('add `keluhan_awal` varchar(255) null', $queries[0]['query']);
        $this->assertStringContainsString('drop `keluhan_awal`', $queries[1]['query']);
    }

    private function walkIn(array $extra = []): void
    {
        $this->create('walk_in', $extra);
    }

    private function create(string $mode, array $extra = []): void
    {
        $this->actingAs($this->cashier)->post($this->url($mode), $this->payload($mode) + $extra)->assertRedirect()->assertSessionHasNoErrors();
    }

    private function payload(string $mode): array
    {
        $payload = ['id_pasien' => $this->patient->id_pasien, 'id_dokter' => $this->doctor->id_dokter];

        return $mode === 'reservation' ? $payload + ['service_date' => '2026-10-19', 'doctor_practice_schedule_id' => $this->scheduleId] : $payload;
    }

    private function url(string $mode): string
    {
        return route($mode === 'reservation' ? 'kasir.pendaftaran.reservasi.store' : 'kasir.pendaftaran.store');
    }

    private function checkIn(VisitRegistration $registration): void
    {
        $this->actingAs($this->cashier)->post(route('kasir.pendaftaran.registration.check-in', $registration))->assertRedirect()->assertSessionHasNoErrors();
    }
}
