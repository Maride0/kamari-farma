<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\User;
use App\Services\DoctorScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationPatientSelectorTest extends TestCase
{
    use RefreshDatabase;

    private function patient(string $id, string $record): Pasien
    {
        return Pasien::create(['id_pasien' => $id, 'nama_pasien' => 'Amelia', 'no_rm' => $record,
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'P', 'no_telp' => 'PRIVATE-PHONE', 'alamat' => 'PRIVATE-ADDRESS']);
    }

    private function setupRegistration(): array
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-26 10:00', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']));
        $doctor = Dokter::create(['id_dokter' => 'DR-SELECT', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $schedule = app(DoctorScheduleService::class)->save($doctor, ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']);

        return [$doctor, $schedule];
    }

    public function test_shared_searchable_control_has_accessible_scrollable_results_and_only_minimal_patient_data(): void
    {
        $this->setupRegistration();
        $this->patient('P1', 'RM001');
        $this->patient('P2', 'RM002');
        $response = $this->get(route('kasir.pendaftaran.index'))->assertOk();
        foreach ($response->viewData('pasiens') as $patient) {
            $this->assertEqualsCanonicalizing(['id_pasien', 'nama_pasien', 'no_rm'], array_keys($patient->getAttributes()));
        }
        $response->assertSee('+ Pasien Baru')->assertSee(route('kasir.pasien.create'), false)
            ->assertSee('max-h-56 overflow-y-auto', false)->assertSee('Pasien tidak ditemukan.')
            ->assertSee('role="combobox"', false)->assertSee('role="listbox"', false)
            ->assertSee(':aria-activedescendant="activeId"', false)->assertSee(':aria-expanded="open.toString()"', false)
            ->assertDontSee('PRIVATE-PHONE')->assertDontSee('PRIVATE-ADDRESS');
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[@id="registration-patient-search"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="registration-patient"]')->length);
        $this->assertSame(2, $xpath->query('//input[@data-shared-patient][@name="id_pasien"]')->length);
        $input = $xpath->query('//*[@id="registration-patient-search"]')->item(0);
        $this->assertFalse($input->hasAttribute('name'));
        $data = json_decode($xpath->query('//*[@data-patients]')->item(0)->getAttribute('data-patients'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['RM001', 'RM002'], array_column($data, 'no_rm'));
    }

    public function test_valid_old_selection_is_restored_for_both_modes_and_deleted_old_id_is_not_selected(): void
    {
        $this->setupRegistration();
        $patient = $this->patient('P1', 'RM001');
        foreach (['walk_in', 'reservation'] as $mode) {
            $html = $this->withSession(['_old_input' => ['id_pasien' => $patient->id_pasien, 'mode' => $mode]])
                ->get(route('kasir.pendaftaran.index'))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<option value="P1"[^>]*selected/', $html);
        }
        $patient->delete();
        $this->withSession(['_old_input' => ['id_pasien' => 'P1']])->get(route('kasir.pendaftaran.index'))
            ->assertOk()->assertDontSee('value="P1"', false);
    }

    public function test_both_registration_modes_still_store_the_authoritative_patient_id(): void
    {
        [$doctor, $schedule] = $this->setupRegistration();
        $walkIn = $this->patient('P1', 'RM001');
        $reservation = $this->patient('P2', 'RM002');
        $this->post(route('kasir.pendaftaran.store'), ['id_pasien' => $walkIn->id_pasien, 'id_dokter' => $doctor->id_dokter])
            ->assertSessionHasNoErrors()->assertRedirect(route('kasir.pendaftaran.index'));
        $this->post(route('kasir.pendaftaran.reservasi.store'), ['id_pasien' => $reservation->id_pasien,
            'id_dokter' => $doctor->id_dokter, 'service_date' => '2026-10-26', 'doctor_practice_schedule_id' => $schedule->id])
            ->assertSessionHasNoErrors()->assertRedirect(route('kasir.pendaftaran.index'));
        $this->assertDatabaseHas('visit_registrations', ['id_pasien' => 'P1', 'source' => 'walk_in']);
        $this->assertDatabaseHas('visit_registrations', ['id_pasien' => 'P2', 'source' => 'reservation']);
    }

    public function test_typed_only_fake_and_deleted_patients_are_rejected_without_creating_visits(): void
    {
        [$doctor, $schedule] = $this->setupRegistration();
        $patient = $this->patient('P1', 'RM001');
        $patient->delete();
        foreach (['', 'Amelia', 'fabricated-id', 'P1'] as $id) {
            foreach (['kasir.pendaftaran.store', 'kasir.pendaftaran.reservasi.store'] as $route) {
                $this->post(route($route), ['id_pasien' => $id, 'id_dokter' => $doctor->id_dokter,
                    'service_date' => '2026-10-26', 'doctor_practice_schedule_id' => $schedule->id])
                    ->assertSessionHasErrors();
            }
        }
        $this->assertDatabaseCount('visit_registrations', 0);
        $this->assertDatabaseCount('rmes', 0);
    }
}
