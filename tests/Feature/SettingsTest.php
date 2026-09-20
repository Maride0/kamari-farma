<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_umum_hides_legacy_ppn_and_price_mode_controls(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.umum'));

        $response->assertOk()
            ->assertSee('Nama Apotek')
            ->assertSee('Telepon')
            ->assertSee('Alamat')
            ->assertDontSee('PPN (%)')
            ->assertDontSee('Mode Harga')
            ->assertDontSee('Pajak & Harga');
    }

    public function test_umum_saves_without_legacy_ppn_or_price_mode_fields(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        Setting::set('vat_percent', '11');
        Setting::set('price_tax_mode', 'exclusive');

        $this->actingAs($admin)
            ->post(route('admin.settings.update'), [
                'section' => 'umum',
                'apotek_name' => 'Apotek Baru',
                'apotek_phone' => '021123',
                'apotek_address' => 'Jalan Baru',
            ])
            ->assertRedirect(route('admin.settings.umum'))
            ->assertSessionHas('success');

        $this->assertSame('Apotek Baru', Setting::get('apotek_name'));
        $this->assertSame('11', (string) Setting::get('vat_percent'));
        $this->assertSame('exclusive', Setting::get('price_tax_mode'));
    }

    public function test_accounting_settings_do_not_expose_legacy_ppn_coa_control(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.settings.akuntansi'))
            ->assertOk()
            ->assertDontSee('PPN Keluaran')
            ->assertDontSee('coa_ppn_keluaran_code');
    }

    public function test_fee_dokter_is_editable_global_honor_setting(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.settings.fee-dokter'))
            ->assertOk()
            ->assertSee('Persentase Honor Dokter (%)')
            ->assertSee('Persentase jasa konsultasi yang menjadi hak dokter pada pembayaran yang berhasil.')
            ->assertSee('value="60"', false)
            ->assertSee('name="doctor_fee_percent"', false)
            ->assertDontSee('Persentase Beban Komisi Dokter');

        $this->actingAs($admin)
            ->post(route('admin.settings.update'), [
                'section' => 'fee-dokter',
                'doctor_fee_percent' => '55',
            ])
            ->assertRedirect(route('admin.settings.fee-dokter'));

        $this->assertSame('55', (string) Setting::get('doctor_fee_percent'));
    }

    public function test_fee_dokter_rejects_out_of_range_values(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
        foreach ([-1, 101] as $value) {
            $this->actingAs($admin)
                ->from(route('admin.settings.fee-dokter'))
                ->post(route('admin.settings.update'), ['section' => 'fee-dokter', 'doctor_fee_percent' => $value])
                ->assertSessionHasErrors('doctor_fee_percent');
        }
    }

    public function test_qris_mdr_is_displayed_as_percentage_and_can_be_saved_as_ratio(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        Setting::set('qris_mdr_percent', '0.007');

        $this->actingAs($admin)
            ->get(route('admin.settings.qris'))
            ->assertOk()
            ->assertSee('value="0.7"', false)
            ->assertDontSee('Coming soon')
            ->assertDontSee('disabled');

        $this->actingAs($admin)
            ->post(route('admin.settings.update'), [
                'section' => 'qris',
                'qris_mdr_percent' => '0.7',
            ])
            ->assertRedirect(route('admin.settings.qris'));

        $this->assertSame('0.007', (string) Setting::get('qris_mdr_percent'));
    }

    public function test_doctor_form_does_not_expose_legacy_fee_override(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dokter.create'))
            ->assertOk()
            ->assertDontSee('name="persentase_fee"', false)
            ->assertDontSee('Persentase Fee Dokter');
    }
}
