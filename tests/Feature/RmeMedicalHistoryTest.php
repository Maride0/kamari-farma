<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RmeHistorySchema;
use Tests\TestCase;

class RmeMedicalHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RmeHistorySchema::create();
    }

    public function test_previous_final_rme_is_shown_for_the_same_patient_and_current_rme_is_excluded(): void
    {
        $doctor = $this->doctor('HISTORY');
        $patient = $this->patient('HISTORY');
        $current = $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'RME-CURRENT', 'Keluhan sekarang');
        $previous = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'RME-PREVIOUS', 'Keluhan terdahulu', [
            'tgl_kunjungan' => '2026-09-10',
            'pemeriksaan' => 'Demam ringan',
            'assessment' => 'Infeksi saluran napas',
            'tindakan' => 'Istirahat dan observasi',
            'diagnosis_text' => 'ISPA',
        ]);

        $history = $this->historyMarkup($this->getCurrentRme($doctor, $current));

        $this->assertStringContainsString('Riwayat Rekam Medis', $history);
        $this->assertStringContainsString('RME-PREVIOUS', $history);
        $this->assertStringContainsString('Keluhan terdahulu', $history);
        $this->assertStringNotContainsString('RME-CURRENT', $history);
        $this->assertSame($previous->id_rme, $previous->refresh()->id_rme);
    }

    public function test_history_is_scoped_to_patient_final_status_and_newest_first(): void
    {
        $doctor = $this->doctor('SCOPE');
        $patient = $this->patient('SCOPE');
        $otherPatient = $this->patient('OTHER');
        $current = $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'RME-SCOPE-CURRENT');
        $older = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'RME-OLDER', 'Older', ['tgl_kunjungan' => '2026-09-14']);
        $newer = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'RME-NEWER', 'Newer', ['tgl_kunjungan' => '2026-09-14']);
        DB::table('rmes')->where('id_rme', $older->id_rme)->update(['registered_at' => '2026-09-14 08:00:00']);
        DB::table('rmes')->where('id_rme', $newer->id_rme)->update(['registered_at' => '2026-09-14 10:00:00']);
        $this->rme($doctor, $patient, Rme::STATUS_DRAFT, 'RME-DRAFT-HISTORY', 'Draft');
        $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'RME-CLAIMED-HISTORY', 'Claimed');
        $this->rme($doctor, $otherPatient, Rme::STATUS_FINAL, 'RME-OTHER-PATIENT', 'Other patient');

        $history = $this->historyMarkup($this->getCurrentRme($doctor, $current));

        $this->assertStringContainsString('RME-NEWER', $history);
        $this->assertStringContainsString('RME-OLDER', $history);
        $this->assertStringNotContainsString('RME-DRAFT-HISTORY', $history);
        $this->assertStringNotContainsString('RME-CLAIMED-HISTORY', $history);
        $this->assertStringNotContainsString('RME-OTHER-PATIENT', $history);
        $this->assertLessThan(strpos($history, 'RME-OLDER'), strpos($history, 'RME-NEWER'));
        $this->assertSame(4, substr_count($history, '14/09/2026'));
    }

    public function test_history_is_read_only_and_nullable_clinical_fields_are_safe(): void
    {
        $doctor = $this->doctor('READONLY');
        $patient = $this->patient('READONLY');
        $current = $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'RME-READONLY-CURRENT');
        $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'RME-NULL-HISTORY', null, [
            'keluhan' => null,
            'pemeriksaan' => null,
            'assessment' => null,
            'tindakan' => null,
            'diagnosis' => null,
            'diagnosis_text' => null,
        ]);

        $history = $this->historyMarkup($this->getCurrentRme($doctor, $current));

        $this->assertStringContainsString('RME-NULL-HISTORY', $history);
        $this->assertStringContainsString('14/09/2026', $history);
        $this->assertStringContainsString('>-<', str_replace(' ', '', $history));
        $this->assertStringNotContainsString('<form', $history);
        $this->assertStringNotContainsString('rme.update', $history);
        $this->assertStringNotContainsString('rme.finalize', $history);
        $this->assertStringNotContainsString('rme.cancel', $history);
    }

    public function test_current_rme_examination_page_still_renders_with_history_section(): void
    {
        $doctor = $this->doctor('CURRENT');
        $patient = $this->patient('CURRENT');
        $current = $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'RME-CURRENT-PAGE');

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $current))
            ->assertOk()
            ->assertSee('Catat Rekam Medis')
            ->assertSee('Riwayat Rekam Medis')
            ->assertSeeInOrder(['Informasi Pasien &amp; Dokter', 'Alergi Pasien', 'Riwayat Rekam Medis', 'Keluhan utama'], false);

        $html = $this->getCurrentRme($doctor, $current);
        $this->assertSame(1, substr_count($html, 'data-rme-history>'));
        $this->assertSame(1, substr_count($html, '>Riwayat Rekam Medis</p>'));
    }

    public function test_historical_vitals_are_displayed_without_modifying_the_visit(): void
    {
        $doctor = $this->doctor('VITALS');
        $patient = $this->patient('VITALS');
        $current = $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'CURRENT-VITALS');
        $icd10 = DB::table('icd10_codes')->insertGetId(['code' => 'R50.9', 'name' => 'Fever, unspecified']);
        $previous = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'PREVIOUS-VITALS', 'Keluhan lama', [
            'tekanan_darah' => '120/80', 'nadi' => 82, 'suhu' => 36.7, 'rr' => 18,
            'spo2' => 98, 'berat_badan' => 65.5, 'lingkar_kepala' => 54.25,
            'lingkar_perut' => 80.25, 'lokasi_nyeri' => 'Perut kanan', 'skala_nyeri' => 4,
            'pemeriksaan' => 'Pemeriksaan lama', 'assessment' => 'Assessment lama', 'tindakan' => 'Plan lama',
            'icd10_code_id' => $icd10,
        ]);
        $before = $previous->fresh()->getAttributes();
        $history = $this->historyMarkup($this->getCurrentRme($doctor, $current));
        foreach (['Tanda Vital', 'TD', '120/80 mmHg', 'Nadi', '82 kali/menit', 'Suhu', '36.7 °C',
            'RR', '18 kali/menit', 'SpO2', '98 %', 'BB', '65.5 kg', 'Lingkar Kepala', '54.25 cm',
            'Lingkar Perut', '80.25 cm', 'Lokasi Nyeri', 'Perut kanan', 'Skala Nyeri', '4 /10',
            'Keluhan lama', 'Pemeriksaan lama', 'Assessment lama', 'Plan lama', 'Diagnosis PREVIOUS-VITALS', 'ICD-10', 'R50.9 - Fever, unspecified', 'Lihat Detail'] as $text) {
            $this->assertStringContainsString($text, $history);
        }
        $this->assertStringNotContainsString('<input', $history);
        $this->assertStringNotContainsString('CURRENT-VITALS', $history);
        $this->assertSame($before, $previous->fresh()->getAttributes());
    }

    public function test_partial_vitals_render_only_populated_fields_including_zero(): void
    {
        $doctor = $this->doctor('PARTIAL');
        $patient = $this->patient('PARTIAL');
        $current = $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'CURRENT-PARTIAL');
        $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'PREVIOUS-PARTIAL', null, [
            'nadi' => 76, 'skala_nyeri' => 0, 'tekanan_darah' => '', 'lokasi_nyeri' => '   ',
        ]);
        $history = $this->historyMarkup($this->getCurrentRme($doctor, $current));
        $this->assertStringContainsString('Tanda Vital', $history);
        $this->assertStringContainsString('76 kali/menit', $history);
        $this->assertStringContainsString('0 /10', $history);
        foreach (['TD', 'Suhu', 'RR', 'SpO2', 'BB', 'Lingkar Kepala', 'Lingkar Perut', 'Lokasi Nyeri'] as $label) {
            $this->assertStringNotContainsString('>'.$label.'</dt>', $history);
        }
        $this->assertSame(2, substr_count($history, '<dt '));
    }

    public function test_legacy_history_without_vitals_omits_the_vital_section(): void
    {
        $doctor = $this->doctor('NO-VITALS');
        $patient = $this->patient('NO-VITALS');
        $current = $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'CURRENT-NO-VITALS');
        $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'PREVIOUS-NO-VITALS', 'Keluhan lama');
        $history = $this->historyMarkup($this->getCurrentRme($doctor, $current));
        $this->assertStringNotContainsString('data-rme-history-vitals', $history);
        $this->assertStringNotContainsString('Tanda Vital', $history);
        $this->assertStringContainsString('Keluhan lama', $history);
        $this->assertStringContainsString('Lihat Detail', $history);
    }

    public function test_viewing_a_final_rme_excludes_later_visits_but_includes_other_doctors_previous_final_visits(): void
    {
        $doctor = $this->doctor('CUTOFF');
        $other = $this->doctor('CUTOFF-OTHER');
        $patient = $this->patient('CUTOFF');
        $current = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'RME-B', null, ['tgl_kunjungan' => '2026-02-01']);
        $this->rme($other, $patient, Rme::STATUS_FINAL, 'RME-A', 'Earlier final', ['tgl_kunjungan' => '2026-01-01']);
        $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'RME-C', 'Future final', ['tgl_kunjungan' => '2026-03-01']);
        $this->rme($doctor, $patient, Rme::STATUS_DRAFT, 'EARLY-DRAFT', null, ['tgl_kunjungan' => '2026-01-01']);
        $this->rme($doctor, $patient, Rme::STATUS_CLAIMED, 'EARLY-CLAIMED', null, ['tgl_kunjungan' => '2026-01-01']);
        $this->rme($doctor, $this->patient('CUTOFF-OTHER'), Rme::STATUS_FINAL, 'OTHER-PATIENT', null, ['tgl_kunjungan' => '2026-01-01']);
        $history = $this->historyMarkup($this->getCurrentRme($doctor, $current));
        $this->assertStringContainsString('RME-A', $history);
        foreach (['RME-B', 'RME-C', 'EARLY-DRAFT', 'EARLY-CLAIMED', 'OTHER-PATIENT'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $history);
        }
    }

    public function test_registered_time_overrides_visit_date_and_mixed_legacy_records_sort_by_effective_chronology(): void
    {
        $doctor = $this->doctor('MIXED');
        $patient = $this->patient('MIXED');
        $current = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'CURRENT-MIXED', null, ['tgl_kunjungan' => '2026-01-01']);
        DB::table('rmes')->where('id_rme', $current->id_rme)->update(['registered_at' => '2026-09-15 10:00:00']);
        $current->refresh();
        $early = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'REGISTERED-EARLY', null, ['tgl_kunjungan' => '2026-12-01']);
        DB::table('rmes')->where('id_rme', $early->id_rme)->update(['registered_at' => '2026-09-13 23:59:59']);
        $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'LEGACY-MIDDLE', null, ['tgl_kunjungan' => '2026-09-14']);
        $recent = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'REGISTERED-RECENT', null, ['tgl_kunjungan' => '2026-01-01']);
        DB::table('rmes')->where('id_rme', $recent->id_rme)->update(['registered_at' => '2026-09-15 09:59:59']);
        $future = $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'REGISTERED-FUTURE', null, ['tgl_kunjungan' => '2026-01-01']);
        DB::table('rmes')->where('id_rme', $future->id_rme)->update(['registered_at' => '2026-09-15 10:00:01']);
        $this->rme($doctor, $patient, Rme::STATUS_FINAL, 'LEGACY-FUTURE', null, ['tgl_kunjungan' => '2026-09-16']);
        $response = $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $current))->assertOk();
        $this->assertSame(['REGISTERED-RECENT', 'LEGACY-MIDDLE', 'REGISTERED-EARLY'], $response->viewData('medicalHistory')->pluck('id_rme')->all());
    }

    public function test_equal_time_and_legacy_midnight_boundaries_use_id_order_consistently(): void
    {
        $doctor = $this->doctor('TIES');
        $patient = $this->patient('TIES');
        $records = [];
        foreach (['RME-A', 'RME-B', 'RME-C', 'RME-D'] as $id) {
            $records[$id] = $this->rme($doctor, $patient, Rme::STATUS_FINAL, $id, null, ['tgl_kunjungan' => '2026-09-15']);
        }
        // Mix an exact midnight timestamp with date-only legacy values.
        DB::table('rmes')->where('id_rme', 'RME-B')->update(['registered_at' => '2026-09-15 00:00:00']);
        foreach (['RME-B' => ['RME-A'], 'RME-C' => ['RME-B', 'RME-A']] as $id => $expected) {
            $response = $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $records[$id]->refresh()))->assertOk();
            $this->assertSame($expected, $response->viewData('medicalHistory')->pluck('id_rme')->all());
        }
        DB::table('rmes')->whereIn('id_rme', ['RME-A', 'RME-B', 'RME-C'])->update(['registered_at' => '2026-09-15 10:00:00']);
        $response = $this->get(route('dokter.ui.rme.show', $records['RME-B']->refresh()))->assertOk();
        $this->assertSame(['RME-A', 'RME-D'], $response->viewData('medicalHistory')->pluck('id_rme')->all());
    }

    private function getCurrentRme(Dokter $doctor, Rme $rme): string
    {
        return $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->getContent();
    }

    private function historyMarkup(string $html): string
    {
        return Str::before(
            Str::after($html, 'data-rme-history>'),
            '</section>'
        );
    }

    private function doctor(string $suffix): Dokter
    {
        $user = User::factory()->create([
            'role' => 'dokter',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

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

    private function rme(Dokter $doctor, Pasien $patient, string $status, string $id, ?string $keluhan = null, array $overrides = []): Rme
    {
        return Rme::create(array_merge([
            'id_rme' => $id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => $status === Rme::STATUS_FINAL ? '2026-09-14' : '2026-09-15',
            'keluhan' => $keluhan,
            'diagnosis_text' => 'Diagnosis '.$id,
            'status_rme' => $status,
        ], $overrides));
    }
}
