<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PendaftaranModeUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_page_renders_one_unified_registration_card(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active', 'email_verified_at' => now()]);
        $html = $this->actingAs($cashier)->get(route('kasir.pendaftaran.index'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'id="patient-registration-card"'));
        $this->assertSame(1, substr_count($html, 'id="registration-patient"'));
        $this->assertSame(1, substr_count($html, 'id="registration-doctor"'));
        $this->assertSame(1, substr_count($html, 'data-unified-reservation-form'));
        $this->assertSame(1, substr_count($html, 'id="reservation-submit"'));
        $this->assertSame(1, substr_count($html, 'id="reservation-date"'));
        $this->assertSame(1, substr_count($html, 'id="reservation-session"'));
        $this->assertStringContainsString('data-mode="walk_in"', $html);
        $this->assertStringContainsString('data-mode="reservation"', $html);
        $this->assertStringContainsString("mode: 'walk_in'", $html);
        $this->assertStringContainsString('+ Pasien Baru', $html);
        $this->assertStringContainsString('Daftarkan pasien untuk kunjungan langsung atau reservasi.', $html);
        $this->assertStringContainsString('action="'.route('kasir.pendaftaran.reservasi.store').'"', $html);
        $this->assertStringContainsString('kasir\\/pendaftaran\\/sessions', $html);
        $this->assertStringContainsString('>Antrean</h3>', $html);
        $this->assertStringContainsString('Daftar pasien pada sesi yang sedang aktif.', $html);
        $this->assertStringNotContainsString('Antrean operasional', $html);
        $this->assertStringNotContainsString('Kunjungan hari ini (draft)', $html);
        $this->assertStringNotContainsString('ID Registrasi</th>', $html);
        $this->assertStringContainsString('id="attendance-confirmation-modal"', $html);
        $this->assertStringContainsString('Konfirmasi Kehadiran', $html);
        $this->assertStringContainsString('Konfirmasi Hadir', $html);
        $doctorPosition = strpos($html, 'id="registration-doctor"');
        $timePosition = strpos($html, 'id="walk-in-registration-time"');
        $complaintPosition = strpos($html, 'id="walk-in-complaint"');
        $this->assertLessThan($timePosition, $doctorPosition);
        $this->assertLessThan($complaintPosition, $timePosition);
        $this->assertStringContainsString('name="keluhan_awal"', $html);
        $this->assertStringNotContainsString('name="registered_at"', $html);
        $this->assertStringContainsString(':class="mode === \'reservation\' ? \'lg:col-span-2\' : \'\'"', $html);
        $doctorField = strpos($html, 'id="shared-doctor-field"');
        $reservationDateField = strpos($html, 'id="reservation-date-field"');
        $reservationSessionField = strpos($html, 'id="reservation-session-field"');
        $this->assertLessThan($reservationDateField, $doctorField);
        $this->assertLessThan($reservationSessionField, $reservationDateField);
        $this->assertStringNotContainsString('border-t border-slate-100 pt-5"><label for="reservation-date"', $html);

        // These IDs and helper text belonged exclusively to the removed legacy card.
        $this->assertStringNotContainsString('id="reservation-patient"', $html);
        $this->assertStringNotContainsString('id="reservation-doctor"', $html);
        $this->assertStringNotContainsString('Buat reservasi telepon untuk sesi praktik yang tersedia.', $html);
        $this->assertStringNotContainsString('route(', $html);

        $registrationEnd = strpos($html, 'id="patient-registration-card"');
        $queueStart = strpos($html, '>Antrean</h3>');
        $this->assertNotFalse($registrationEnd);
        $this->assertNotFalse($queueStart);
        $this->assertLessThan($queueStart, $registrationEnd);
    }
}
