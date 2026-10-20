<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RmeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_registration_creates_an_assigned_draft(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor('A');
        $patient = $this->patient('A');
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-09-14 09:00:00', config('app.timezone')));
        app(\App\Services\DoctorScheduleService::class)->save($doctor, [
            'weekday' => 1, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);

        $this->actingAs($cashier)->post(route('kasir.pendaftaran.store'), [
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'keluhan' => 'Demam',
        ])->assertRedirect(route('kasir.pendaftaran.index'));

        $this->assertDatabaseHas('rmes', [
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'status_rme' => Rme::STATUS_DRAFT,
        ]);
    }

    public function test_doctor_standalone_workflow_creates_an_owned_draft_until_explicit_examination(): void
    {
        $doctor = $this->doctor('A');
        $patient = $this->patient('A');
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-09-14 09:00:00', config('app.timezone')));
        app(\App\Services\DoctorScheduleService::class)->save($doctor, [
            'weekday' => 1, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);

        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.store-from-pasien'), [
            'pasien_id' => $patient->id_pasien,
        ])->assertRedirect();

        $this->assertDatabaseHas('rmes', [
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'status_rme' => Rme::STATUS_DRAFT,
        ]);
        $this->assertDatabaseHas('e_reseps', [
            'id_pasien' => $patient->id_pasien,
            'status_eresep' => 'draft',
        ]);
        $prescription = \App\Models\EResep::sole();
        $this->assertNotNull($prescription->id_rme);
        $this->assertSame($patient->id_pasien, $prescription->rme->id_pasien);
        $this->assertSame($doctor->id_dokter, $prescription->rme->id_dokter);
        $this->assertSame('internal', $prescription->source);

    }

    public function test_get_show_never_claims_a_draft(): void
    {
        $doctor = $this->doctor('A');
        $rme = $this->rme($doctor, Rme::STATUS_DRAFT);

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('DRAFT')
            ->assertSee('Mulai Pemeriksaan');

        $this->assertSame(Rme::STATUS_DRAFT, $rme->refresh()->status_rme);
    }

    public function test_doctor_rme_shows_patient_allergy_information(): void
    {
        $doctor = $this->doctor('ALLERGY');
        $patient = $this->patient('ALLERGY');
        $patient->update(['alergi' => 'Penisilin']);
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED, 'RME-ALLERGY', ['id_pasien' => $patient->id_pasien]);

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('Alergi Pasien')
            ->assertSee('Penisilin');

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.pasien.show', $patient))
            ->assertOk()
            ->assertSee('Alergi pasien saat ini')
            ->assertSee('Penisilin');
    }

    public function test_cashier_cannot_replace_patient_allergy_or_rme_data(): void
    {
        $cashier = $this->user('kasir');
        $patient = $this->patient('ALLERGY-EDIT');
        $patient->update(['alergi' => 'Existing allergy']);
        $rme = $this->rme(null, Rme::STATUS_FINAL, 'RME-ALLERGY-EDIT', ['id_pasien' => $patient->id_pasien]);

        $this->actingAs($cashier)
            ->put(route('kasir.pasien.update', $patient), [
                'nama_pasien' => $patient->nama_pasien,
                'tgl_lahir' => '1990-01-01',
                'jenis_kelamin' => 'L',
                'no_telp' => '081234567890',
                'alergi' => 'Aspirin',
            ])
            ->assertRedirect(route('kasir.pasien.index'));

        $this->assertSame('Existing allergy', $patient->refresh()->alergi);
        $this->assertSame($patient->id_pasien, $rme->refresh()->id_pasien);
    }

    public function test_patient_update_without_allergy_keeps_existing_value(): void
    {
        $cashier = $this->user('kasir');
        $patient = $this->patient('ALLERGY-KEEP');
        $patient->update(['alergi' => 'Lateks']);

        $this->actingAs($cashier)
            ->put(route('kasir.pasien.update', $patient), [
                'nama_pasien' => $patient->nama_pasien,
                'tgl_lahir' => '1990-01-01',
                'jenis_kelamin' => 'L',
                'no_telp' => '081234567891',
            ])
            ->assertRedirect(route('kasir.pasien.index'));

        $this->assertSame('Lateks', $patient->refresh()->alergi);
    }

    public function test_cashier_cannot_clear_existing_allergy(): void
    {
        $cashier = $this->user('kasir');
        $patient = $this->patient('ALLERGY-CLEAR');
        $patient->update(['alergi' => 'Kacang']);

        $this->actingAs($cashier)
            ->put(route('kasir.pasien.update', $patient), [
                'nama_pasien' => $patient->nama_pasien,
                'tgl_lahir' => '1990-01-01',
                'jenis_kelamin' => 'L',
                'no_telp' => '081234567892',
                'alergi' => '',
            ])
            ->assertRedirect(route('kasir.pasien.index'));

        $this->assertSame('Kacang', $patient->refresh()->alergi);
    }

    public function test_active_rmes_are_restricted_to_the_assigned_or_owning_doctor(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $draft = $this->rme($owner, Rme::STATUS_DRAFT, 'RME-DRAFT');
        $claimed = $this->rme($owner, Rme::STATUS_CLAIMED, 'RME-CLAIMED');

        $this->actingAs($other->user)->get(route('dokter.ui.rme.show', $draft))->assertForbidden();
        $this->actingAs($other->user)->get(route('dokter.ui.rme.show', $claimed))->assertForbidden();
    }

    public function test_other_doctors_can_read_a_final_rme_as_read_only(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $rme = $this->rme($owner, Rme::STATUS_FINAL);

        $this->actingAs($other->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('FINAL')
            ->assertDontSee('Simpan Rekam Medis')
            ->assertDontSee('Mulai Pemeriksaan');
    }

    public function test_assigned_doctor_can_claim_a_draft_via_post(): void
    {
        $doctor = $this->doctor('A');
        $rme = $this->rme($doctor, Rme::STATUS_DRAFT);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.claim', $rme))
            ->assertRedirect(route('dokter.ui.rme.show', $rme))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Pemeriksaan pasien dimulai.');

        $rme->refresh();
        $this->assertSame(Rme::STATUS_CLAIMED, $rme->status_rme);
        $this->assertSame($doctor->id_dokter, $rme->id_dokter);
    }

    public function test_repeated_claim_by_the_same_doctor_is_idempotent(): void
    {
        $doctor = $this->doctor('A');
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.claim', $rme))
            ->assertRedirect(route('dokter.ui.rme.show', $rme))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Pemeriksaan pasien dimulai.');

        $this->assertDatabaseHas('rmes', [
            'id_rme' => $rme->id_rme,
            'id_dokter' => $doctor->id_dokter,
            'status_rme' => Rme::STATUS_CLAIMED,
        ]);
    }

    public function test_other_doctor_cannot_claim_an_assigned_draft(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $rme = $this->rme($owner, Rme::STATUS_DRAFT);

        $this->actingAs($other->user)
            ->from(route('dokter.ui.rme.index'))
            ->post(route('dokter.ui.rme.claim', $rme))
            ->assertSessionHasErrors('claim');

        $this->assertSame(Rme::STATUS_DRAFT, $rme->refresh()->status_rme);
        $this->assertSame($owner->id_dokter, $rme->id_dokter);
    }

    public function test_unassigned_draft_cannot_be_claimed(): void
    {
        $doctor = $this->doctor('A');
        $rme = $this->rme(null, Rme::STATUS_DRAFT);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.claim', $rme))
            ->assertSessionHasErrors('claim');

        $this->assertSame(Rme::STATUS_DRAFT, $rme->refresh()->status_rme);
        $this->assertNull($rme->id_dokter);
    }

    public function test_draft_cannot_be_updated_or_finalized_before_claim(): void
    {
        $doctor = $this->doctor('A');
        $rme = $this->rme($doctor, Rme::STATUS_DRAFT);

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Diubah'])
            ->assertSessionHasErrors('rme');

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.finalize', $rme), $this->clinicalPayload())
            ->assertSessionHasErrors('rme');

        $rme->refresh();
        $this->assertSame(Rme::STATUS_DRAFT, $rme->status_rme);
        $this->assertSame('Keluhan awal', $rme->keluhan);
    }

    public function test_only_owner_can_update_a_claimed_rme(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $rme = $this->rme($owner, Rme::STATUS_CLAIMED);

        $this->actingAs($other->user)
            ->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Dokter lain'])
            ->assertSessionHasErrors('rme');

        $this->actingAs($owner->user)
            ->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Keluhan pemilik'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Keluhan pemilik', $rme->refresh()->keluhan);
    }

    public function test_only_owner_can_finalize_a_clinically_complete_claimed_rme(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $rme = $this->rme($owner, Rme::STATUS_CLAIMED);

        $this->actingAs($other->user)
            ->post(route('dokter.ui.rme.finalize', $rme), $this->clinicalPayload())
            ->assertSessionHasErrors('rme');
        $this->assertSame(Rme::STATUS_CLAIMED, $rme->refresh()->status_rme);

        $this->actingAs($owner->user)
            ->post(route('dokter.ui.rme.finalize', $rme), $this->clinicalPayload())
            ->assertSessionHasNoErrors();

        $this->assertSame(Rme::STATUS_FINAL, $rme->refresh()->status_rme);
    }

    public function test_finalization_preserves_existing_clinical_requirements(): void
    {
        $doctor = $this->doctor('A');
        $missingComplaint = $this->rme($doctor, Rme::STATUS_CLAIMED, 'RME-NO-COMPLAINT', [
            'keluhan' => null,
        ]);
        $missingDiagnosis = $this->rme($doctor, Rme::STATUS_CLAIMED, 'RME-NO-DIAGNOSIS', [
            'diagnosis' => null,
            'diagnosis_text' => null,
        ]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.finalize', $missingComplaint))
            ->assertSessionHasErrors('rme');
        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.finalize', $missingDiagnosis), ['keluhan' => 'Keluhan ada'])
            ->assertSessionHasErrors('rme');

        $this->assertSame(Rme::STATUS_CLAIMED, $missingComplaint->refresh()->status_rme);
        $this->assertSame(Rme::STATUS_CLAIMED, $missingDiagnosis->refresh()->status_rme);
    }

    public function test_final_rme_cannot_be_updated_reclaimed_or_deleted(): void
    {
        $doctor = $this->doctor('A');
        $rme = $this->rme($doctor, Rme::STATUS_FINAL);

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Diubah'])
            ->assertSessionHasErrors('rme');

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.claim', $rme))
            ->assertSessionHasErrors('claim');

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', [
            'id_rme' => $rme->id_rme,
            'status_rme' => Rme::STATUS_FINAL,
            'keluhan' => 'Keluhan awal',
        ]);
    }

    public function test_index_and_patient_history_apply_active_ownership_and_shared_final_policy(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $patient = $this->patient('SHARED');
        $ownDraft = $this->rme($owner, Rme::STATUS_DRAFT, 'RME-OWN-DRAFT', ['id_pasien' => $patient->id_pasien]);
        $ownClaimed = $this->rme($owner, Rme::STATUS_CLAIMED, 'RME-OWN-CLAIMED', ['id_pasien' => $patient->id_pasien]);
        $otherDraft = $this->rme($other, Rme::STATUS_DRAFT, 'RME-OTHER-DRAFT', ['id_pasien' => $patient->id_pasien]);
        $otherClaimed = $this->rme($other, Rme::STATUS_CLAIMED, 'RME-OTHER-CLAIMED', ['id_pasien' => $patient->id_pasien]);
        $sharedFinal = $this->rme($other, Rme::STATUS_FINAL, 'RME-SHARED-FINAL', ['id_pasien' => $patient->id_pasien]);

        foreach ([route('dokter.ui.rme.index'), route('dokter.ui.pasien.show', $patient)] as $uri) {
            $response = $this->actingAs($owner->user)->get($uri)->assertOk();
            $response->assertSee($ownDraft->id_rme);
            $response->assertSee($ownClaimed->id_rme);
            $response->assertSee($sharedFinal->id_rme);
            $response->assertDontSee($otherDraft->id_rme);
            $response->assertDontSee($otherClaimed->id_rme);
        }
    }

    public function test_dashboard_and_queue_distinguish_draft_claimed_and_final(): void
    {
        $doctor = $this->doctor('A');
        $this->rme($doctor, Rme::STATUS_DRAFT, 'RME-DRAFT');
        $this->rme($doctor, Rme::STATUS_CLAIMED, 'RME-CLAIMED');
        $this->rme($doctor, Rme::STATUS_FINAL, 'RME-FINAL');

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.dashboard'))
            ->assertOk()
            ->assertViewHas('todayQueueCount', 1)
            ->assertViewHas('inProgressCount', 1)
            ->assertViewHas('completedCount', 1)
            ->assertSee('Sedang Diperiksa');

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.antrian.index'))
            ->assertOk()
            ->assertSee('DRAFT')
            ->assertSee('Sedang Diperiksa')
            ->assertDontSee('RME-FINAL');
    }

    public function test_claimed_rme_rejects_doctor_reassignment_payload(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $rme = $this->rme($owner, Rme::STATUS_CLAIMED);
        $this->actingAs($owner->user)->put(route('dokter.ui.rme.update', $rme), [
            'id_dokter' => $other->id_dokter, 'keluhan' => 'Attempted change',
        ])->assertSessionHasErrors('id_dokter');
        $this->assertSame($owner->id_dokter, $rme->refresh()->id_dokter);
    }

    public function test_registered_doctor_cannot_be_replaced_or_cleared_on_the_model(): void
    {
        $owner = $this->doctor('A');
        $other = $this->doctor('B');
        $rme = $this->rme($owner, Rme::STATUS_DRAFT);
        foreach ([$other->id_dokter, null] as $doctorId) {
            try {
                $rme->update(['id_dokter' => $doctorId]);
                $this->fail('Registered doctor must remain assigned.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertArrayHasKey('id_dokter', $exception->errors());
            }
            $this->assertSame($owner->id_dokter, $rme->refresh()->id_dokter);
        }
    }

    public function test_cashier_creation_ignores_allergy_and_forms_have_no_allergy_input(): void
    {
        $cashier = $this->user('kasir');
        $this->actingAs($cashier)->post(route('kasir.pasien.store'), [
            'nama_pasien' => 'New patient', 'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L', 'no_telp' => '081234567899', 'alergi' => 'Injected allergy',
        ])->assertRedirect(route('kasir.pasien.index'));
        $patient = Pasien::where('no_telp', '081234567899')->firstOrFail();
        $this->assertNull($patient->alergi);
        foreach ([route('kasir.pasien.create'), route('kasir.pasien.edit', $patient)] as $uri) {
            $this->get($uri)->assertOk()->assertDontSee('name="alergi"', false);
        }
    }

    public function test_doctor_can_add_replace_and_intentionally_clear_current_allergy_without_other_writes(): void
    {
        $doctor = $this->doctor('ALLERGY-WRITE');
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $patient = $rme->pasien;
        $demographics = \Illuminate\Support\Arr::except($patient->getAttributes(), ['alergi', 'updated_at']);
        $tables = \Illuminate\Support\Facades\Schema::getTableListing();
        $before = [];
        foreach ($tables as $table) {
            if ($table !== 'pasiens') {
                $before[$table] = \Illuminate\Support\Facades\DB::table($table)->get()->toJson();
            }
        }
        foreach (['Penisilin', 'Lateks', str_repeat('a', 2000), null, 'Legacy value', ''] as $value) {
            $this->actingAs($doctor->user)->put(route('dokter.ui.rme.alergi.update', $rme), [
                'alergi' => $value, 'keluhan' => 'Must not change', 'status_rme' => 'final',
                'diagnosis_text' => 'Must not change', 'nadi' => 999,
                'id_pasien' => 'unrelated', 'layanan_qty' => [10],
            ])->assertRedirect(route('dokter.ui.rme.show', $rme));
            $this->assertSame($value === '' ? null : $value, $patient->refresh()->alergi);
        }
        $this->assertSame($demographics, \Illuminate\Support\Arr::except($patient->refresh()->getAttributes(), ['alergi', 'updated_at']));
        foreach ($before as $table => $rows) {
            $this->assertSame($rows, \Illuminate\Support\Facades\DB::table($table)->get()->toJson(), $table);
        }
        $this->assertSame($tables, \Illuminate\Support\Facades\Schema::getTableListing());
    }

    public function test_allergy_validation_rejects_missing_non_string_and_overlength_values(): void
    {
        $doctor = $this->doctor('ALLERGY-VALID');
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $rme->pasien->update(['alergi' => 'Existing']);
        foreach ([[], ['alergi' => ['invalid']], ['alergi' => 123], ['alergi' => str_repeat('a', 2001)]] as $payload) {
            $this->actingAs($doctor->user)->put(route('dokter.ui.rme.alergi.update', $rme), $payload)
                ->assertSessionHasErrors('alergi');
            $this->assertSame('Existing', $rme->pasien->refresh()->alergi);
        }
    }

    public function test_allergy_endpoint_enforces_roles_ownership_profile_and_claimed_status(): void
    {
        $owner = $this->doctor('ALLERGY-OWNER');
        $other = $this->doctor('ALLERGY-OTHER');
        $rme = $this->rme($owner, Rme::STATUS_CLAIMED);
        $rme->pasien->update(['alergi' => 'Existing']);
        foreach ([$other->user, $this->user('kasir'), $this->user('admin'), $this->user('dokter')] as $actor) {
            $this->actingAs($actor)->put(route('dokter.ui.rme.alergi.update', $rme), ['alergi' => 'Forbidden'])
                ->assertForbidden();
        }
        foreach ([Rme::STATUS_DRAFT, Rme::STATUS_FINAL] as $status) {
            $rme->update(['status_rme' => $status]);
            $this->actingAs($owner->user)->put(route('dokter.ui.rme.alergi.update', $rme), ['alergi' => 'Forbidden'])
                ->assertForbidden();
        }
        $this->assertSame('Existing', $rme->pasien->refresh()->alergi);
        $admin = $this->user('admin');
        $this->actingAs($admin)->put(route('kasir.pasien.update', $rme->pasien), ['alergi' => 'Forbidden'])->assertForbidden();
        $this->post(route('kasir.pasien.store'), ['alergi' => 'Forbidden'])->assertForbidden();
    }

    public function test_current_allergy_wording_and_editability_on_active_and_final_rmes(): void
    {
        $doctor = $this->doctor('ALLERGY-UI');
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $rme))->assertOk()
            ->assertSee('Belum ada alergi yang tercatat.')
            ->assertSee('name="alergi"', false)
            ->assertSee('Catatan Alergi')->assertSee('Perubahan akan disimpan bersama rekam medis.')
            ->assertSeeInOrder(['Alergi Pasien', 'Subjective']);
        $rme->update(['status_rme' => Rme::STATUS_FINAL]);
        $rme->pasien->update(['alergi' => 'Current legacy allergy']);
        $other = $this->doctor('ALLERGY-READER');
        $this->actingAs($other->user)->get(route('dokter.ui.rme.show', $rme))->assertOk()
            ->assertSee('Alergi Pasien')->assertSee('Current legacy allergy')
            ->assertDontSee('bukan catatan alergi pada kunjungan ini')
            ->assertDontSee('Riwayat Alergi')->assertDontSee('name="alergi"', false);
        $this->get(route('dokter.ui.pasien.show', $rme->pasien))->assertOk()
            ->assertSee('Alergi pasien saat ini')->assertDontSee('name="alergi"', false);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    private function doctor(string $suffix): Dokter
    {
        $user = $this->user('dokter');

        return Dokter::create([
            'id_dokter' => 'DR-'.$suffix,
            'user_id' => $user->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function patient(string $suffix): Pasien
    {
        return Pasien::create([
            'id_pasien' => 'PSN-'.$suffix,
            'no_rm' => 'RM-'.$suffix,
            'nama_pasien' => 'Pasien '.$suffix,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
    }

    private function rme(?Dokter $doctor, string $status, string $id = 'RME-TEST', array $overrides = []): Rme
    {
        $patientId = $overrides['id_pasien'] ?? $this->patient($id)->id_pasien;

        return Rme::create(array_merge([
            'id_rme' => $id,
            'id_pasien' => $patientId,
            'id_dokter' => $doctor?->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'keluhan' => 'Keluhan awal',
            'diagnosis_text' => 'Diagnosis awal',
            'status_rme' => $status,
        ], $overrides));
    }

    private function clinicalPayload(): array
    {
        return [
            'keluhan' => 'Keluhan lengkap',
            'diagnosis_text' => 'Diagnosis lengkap',
        ];
    }
}
