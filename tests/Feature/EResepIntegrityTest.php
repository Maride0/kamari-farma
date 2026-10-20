<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Pasien;
use App\Models\Rme;
use App\Services\EResepService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class EResepIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_owner_can_create_and_edit_a_draft_for_an_active_rme(): void
    {
        $doctor = $this->doctor('ACTIVE');
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $service = app(EResepService::class);

        $eresep = $service->createFromFinalRme($rme, $doctor);
        $service->updateDraft($eresep, $doctor, ['catatan' => 'Catatan'], null);

        $this->assertSame('Catatan', $eresep->refresh()->catatan);
    }

    public function test_final_rme_rejects_new_draft_creation(): void
    {
        $doctor = $this->doctor('FINAL');
        $rme = $this->rme($doctor, Rme::STATUS_FINAL);
        $service = app(EResepService::class);

        $this->expectException(RuntimeException::class);
        $service->createFromFinalRme($rme, $doctor);

    }

    public function test_draft_rme_cannot_create_or_edit_an_internal_draft(): void
    {
        $doctor = $this->doctor('DRAFT');
        $rme = $this->rme($doctor, Rme::STATUS_DRAFT);
        $service = app(EResepService::class);

        try {
            $service->createFromFinalRme($rme, $doctor);
            $this->fail('A draft RME must not create an internal e-resep.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('harus sudah diklaim', $exception->getMessage());
        }

        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $rme->id_pasien,
            'status_eresep' => 'draft',
        ]);

        $this->expectException(RuntimeException::class);
        $service->updateDraft($eresep, $doctor, ['catatan' => 'Tidak boleh'], null);
    }

    public function test_existing_draft_linked_to_final_rme_cannot_be_edited(): void
    {
        $doctor = $this->doctor('FINAL-EDIT');
        $rme = $this->rme($doctor, Rme::STATUS_FINAL);
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $rme->id_pasien,
            'tgl_eresep' => now()->toDateString(),
            'status_eresep' => 'draft',
        ]);

        $this->expectException(RuntimeException::class);
        app(EResepService::class)->updateDraft($eresep, $doctor, ['catatan' => 'Tidak boleh'], null);
    }

    public function test_final_prescription_linked_to_final_rme_remains_readable(): void
    {
        $doctor = $this->doctor('READ');
        $rme = $this->rme($doctor, Rme::STATUS_FINAL);
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $rme->id_pasien,
            'tgl_eresep' => now()->toDateString(),
        ]);
        $eresep->forceFill(['status_eresep' => 'final'])->save();

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.eresep.show', $eresep))
            ->assertOk()
            ->assertSee('FINAL')->assertDontSee('e-Resep final. Siap ditarik kasir.');
    }

    public function test_other_doctor_cannot_access_prescription_by_id(): void
    {
        $owner = $this->doctor('OWNER');
        $other = $this->doctor('OTHER');
        $rme = $this->rme($owner, Rme::STATUS_CLAIMED);
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $rme->id_pasien,
            'status_eresep' => 'draft',
        ]);

        $this->actingAs($other->user)
            ->get(route('dokter.ui.eresep.show', $eresep))
            ->assertForbidden();
    }

    public function test_unassigned_internal_rme_prescription_is_forbidden(): void
    {
        $doctor = $this->doctor('UNASSIGNED');
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $rme->forceFill(['id_dokter' => null])->saveQuietly();
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $rme->id_pasien,
            'status_eresep' => 'draft',
        ]);

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.eresep.show', $eresep))
            ->assertForbidden();
    }

    public function test_broken_standalone_doctor_route_is_no_longer_exposed(): void
    {
        $this->assertFalse(Route::has('dokter.ui.eresep.store-standalone'));
    }

    private function rme(Dokter $doctor, string $status): Rme
    {
        $patient = Pasien::create([
            'id_pasien' => 'PSN-'.$this->nextId(),
            'no_rm' => 'RM-'.$this->nextId(),
            'nama_pasien' => 'Pasien '.$this->nextId(),
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);

        return Rme::create([
            'id_rme' => 'RME-'.$this->nextId(),
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => $status,
        ]);
    }

    private function doctor(string $suffix): Dokter
    {
        $user = \App\Models\User::factory()->create([
            'role' => 'dokter',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        return Dokter::create([
            'id_dokter' => 'DR-'.$suffix.'-'.$this->nextId(),
            'user_id' => $user->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT);
    }
}
