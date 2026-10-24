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
            ->assertSee('SIA')
            ->assertSee('Telepon')
            ->assertSee('Alamat')
            ->assertSee('Jam Operasional')
            ->assertSee('Nama APA')
            ->assertSee('SIPA')
            ->assertSee('STRA')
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

    public function test_umum_loads_and_saves_pharmacy_identity_fields(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        Setting::set('apotek_sia', 'SIA-LAMA');
        Setting::set('apotek_operational_hours', 'Senin-Jumat');
        Setting::set('apoteker_penanggung_jawab_name', 'Apoteker Lama');
        Setting::set('apoteker_sipa', 'SIPA-LAMA');
        Setting::set('apoteker_stra', 'STRA-LAMA');

        $this->actingAs($admin)
            ->get(route('admin.settings.umum'))
            ->assertOk()
            ->assertSee('SIA-LAMA')
            ->assertSee('Senin-Jumat')
            ->assertSee('Apoteker Lama')
            ->assertSee('SIPA-LAMA')
            ->assertSee('STRA-LAMA');

        $this->actingAs($admin)
            ->post(route('admin.settings.update'), [
                'section' => 'umum',
                'apotek_name' => 'Apotek Kamari Farma',
                'apotek_sia' => '140422001411140003',
                'apotek_phone' => '08111406662',
                'apotek_address' => 'Jl. Musyawarah No. 49A',
                'apotek_operational_hours' => 'Setiap Hari, 07.30 - 21.30 WIB',
                'apoteker_penanggung_jawab_name' => 'apt. Septa Rahmadini, S. Farm',
                'apoteker_sipa' => '446.08/125-DPMPTSP/OL/2024',
                'apoteker_stra' => 'CL00001008980586',
            ])
            ->assertRedirect(route('admin.settings.umum'));

        $this->assertSame('140422001411140003', Setting::get('apotek_sia'));
        $this->assertSame('Setiap Hari, 07.30 - 21.30 WIB', Setting::get('apotek_operational_hours'));
        $this->assertSame('apt. Septa Rahmadini, S. Farm', Setting::get('apoteker_penanggung_jawab_name'));
        $this->assertSame('446.08/125-DPMPTSP/OL/2024', Setting::get('apoteker_sipa'));
        $this->assertSame('CL00001008980586', Setting::get('apoteker_stra'));
    }

    public function test_umum_accepts_empty_optional_identity_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);

        $this->actingAs($admin)
            ->post(route('admin.settings.update'), [
                'section' => 'umum',
                'apotek_name' => 'Apotek Kamari Farma',
                'apotek_sia' => '',
                'apotek_phone' => '',
                'apotek_address' => '',
                'apotek_operational_hours' => '',
                'apoteker_penanggung_jawab_name' => '',
                'apoteker_sipa' => '',
                'apoteker_stra' => '',
            ])
            ->assertRedirect(route('admin.settings.umum'));

        $this->assertSame('', Setting::get('apotek_sia'));
        $this->assertSame('', Setting::get('apoteker_stra'));
    }

    public function test_umum_rejects_oversized_identity_fields(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
        $oversized = static fn (int $length): string => str_repeat('x', $length);

        $this->actingAs($admin)
            ->from(route('admin.settings.umum'))
            ->post(route('admin.settings.update'), [
                'section' => 'umum',
                'apotek_name' => 'Apotek Kamari Farma',
                'apotek_sia' => $oversized(101),
                'apotek_phone' => '',
                'apotek_address' => '',
                'apotek_operational_hours' => $oversized(256),
                'apoteker_penanggung_jawab_name' => $oversized(256),
                'apoteker_sipa' => $oversized(101),
                'apoteker_stra' => $oversized(101),
            ])
            ->assertSessionHasErrors([
                'apotek_sia',
                'apotek_operational_hours',
                'apoteker_penanggung_jawab_name',
                'apoteker_sipa',
                'apoteker_stra',
            ]);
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
            ->assertSee('Rp100.000')
            ->assertDontSee('Coming soon')
            ->assertDontSee('disabled');

        $this->actingAs($admin)
            ->post(route('admin.settings.update'), [
                'section' => 'qris',
                'qris_mdr_percent' => '0.7',
                'qris_mdr_free_threshold' => 100000,
            ])
            ->assertRedirect(route('admin.settings.qris'));

        $this->assertSame('0.007', (string) Setting::get('qris_mdr_percent'));
    }

    public function test_r1_invalid_mdr_settings_do_not_persist_either_value(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Setting::set('qris_mdr_percent', '0.007');
        Setting::set('qris_mdr_free_threshold', '100000');
        foreach ([
            ['qris_mdr_percent', -1], ['qris_mdr_percent', 101], ['qris_mdr_percent', 'abc'],
            ['qris_mdr_free_threshold', -1], ['qris_mdr_free_threshold', '1.5'],
            ['qris_mdr_free_threshold', 2147483648], ['qris_mdr_free_threshold', 'abc'],
            ['qris_mdr_free_threshold', null],
        ] as [$field, $value]) {
            $this->actingAs($admin)->post(route('admin.settings.update'), array_replace([
                'section' => 'qris', 'qris_mdr_percent' => '1', 'qris_mdr_free_threshold' => 0,
            ], [$field => $value]))->assertSessionHasErrors($field);
            $this->assertSame('0.007', Setting::get('qris_mdr_percent'));
            $this->assertSame('100000', Setting::get('qris_mdr_free_threshold'));
        }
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
