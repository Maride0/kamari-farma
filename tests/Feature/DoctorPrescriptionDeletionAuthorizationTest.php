<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Services\EResepService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DoctorPrescriptionDeletionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_standalone_create_delete_and_bulk_delete_routes_are_not_exposed(): void
    {
        foreach ([
            'dokter.ui.eresep.create',
            'dokter.ui.eresep.store-from-rme',
            'dokter.ui.eresep.store-from-pasien',
            'dokter.ui.eresep.cancel',
            'dokter.ui.eresep.bulkDelete',
        ] as $route) {
            $this->assertFalse(Route::has($route));
        }
    }

    public function test_crafted_legacy_create_and_delete_requests_are_rejected_without_data_changes(): void
    {
        $doctor = $this->doctor();
        $draft = $this->prescription($doctor, 'draft');

        foreach ([
            ['get', '/dokter/ui/eresep/create'],
            ['post', '/dokter/ui/eresep/from-pasien'],
            ['post', '/dokter/ui/eresep/from-rme'],
            ['post', '/dokter/ui/eresep/bulk-delete'],
            ['post', '/dokter/ui/eresep/'.$draft->id_eresep.'/cancel'],
        ] as [$method, $uri]) {
            $response = $this->actingAs($doctor->user)->{$method}($uri);
            $this->assertContains($response->getStatusCode(), [404, 405]);
        }

        $this->assertDatabaseCount('e_reseps', 1);
        $this->assertDatabaseHas('e_reseps', ['id_eresep' => $draft->id_eresep]);
    }

    #[DataProvider('prescriptionStatuses')]
    public function test_service_rejects_deletion_for_draft_and_final_history(string $status): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, $status);

        try {
            app(EResepService::class)->deleteDrafts([$prescription->id_eresep], $doctor);
            $this->fail('e-Resep history must never be deleted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('e-Resep merupakan riwayat klinis dan tidak dapat dihapus.', $exception->getMessage());
        }

        $this->assertDatabaseHas('e_reseps', ['id_eresep' => $prescription->id_eresep]);
    }

    public static function prescriptionStatuses(): array
    {
        return [
            'draft' => ['draft'],
            'final' => ['final'],
        ];
    }

    public function test_index_has_no_standalone_or_bulk_controls_and_only_active_draft_is_labeled_editable(): void
    {
        $doctor = $this->doctor();
        $draft = $this->prescription($doctor, 'draft');
        $final = $this->prescription($doctor, 'final');

        $response = $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.index'));

        $response->assertOk()
            ->assertDontSee('+ Buat e-Resep')
            ->assertDontSee('Hapus Terpilih')
            ->assertDontSee('name="ids[]"', false)
            ->assertSee($draft->id_eresep)
            ->assertSee($final->id_eresep)
            ->assertSee('Edit')
            ->assertSee('Lihat')
            ->assertSee('Cetak');
    }

    private function prescription(Dokter $doctor, string $status): EResep
    {
        $patient = Pasien::create([
            'id_pasien' => 'PSN-'.$this->nextId(),
            'no_rm' => 'RM-'.$this->nextId(),
            'nama_pasien' => 'Pasien R4',
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
        $rme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(),
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => today(),
            'status_rme' => $status === 'final' ? Rme::STATUS_FINAL : Rme::STATUS_CLAIMED,
        ]);
        $prescription = new EResep([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $patient->id_pasien,
            'tgl_eresep' => today(),
        ]);
        $prescription->forceFill(['source' => 'internal', 'status_eresep' => $status])->save();

        return $prescription;
    }

    private function doctor(): Dokter
    {
        return Dokter::create([
            'id_dokter' => 'DR-'.$this->nextId(),
            'user_id' => User::factory()->create([
                'role' => 'dokter', 'status' => 'active', 'email_verified_at' => now(),
            ])->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT);
    }
}
