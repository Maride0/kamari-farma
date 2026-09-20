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
}
