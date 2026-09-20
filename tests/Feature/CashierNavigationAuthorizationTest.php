<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashierNavigationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_sees_only_operational_and_patient_navigation(): void
    {
        $response = $this->actingAs($this->user('kasir'))->get(route('kasir.dashboard'));

        $response->assertOk()
            ->assertSeeInOrder(['Utama', 'Dashboard', 'Operasional', 'Pendaftaran', 'POS', 'Riwayat', 'Pasien'])
            ->assertDontSee('Master')
            ->assertDontSee('Items')
            ->assertDontSee('Satuan')
            ->assertDontSee('COA');
    }

    public function test_cashier_retains_registration_patient_and_pos_item_search_access(): void
    {
        $cashier = $this->user('kasir');

        $this->actingAs($cashier)->get(route('kasir.pendaftaran.index'))->assertOk();
        $this->actingAs($cashier)->get(route('kasir.pasien.index'))->assertOk();
        $this->actingAs($cashier)->getJson(route('kasir.pos.items.search', ['q' => '']))
            ->assertOk()
            ->assertJsonStructure(['items', 'next_page']);
    }

    public function test_cashier_is_forbidden_from_master_data_management_but_admin_retains_access(): void
    {
        $cashier = $this->user('kasir');
        foreach (['kasir.items.index', 'kasir.satuan.index', 'kasir.coa.index'] as $route) {
            $this->actingAs($cashier)->get(route($route))->assertForbidden();
        }

        $admin = $this->user('admin');
        foreach (['admin.items.index', 'admin.satuan.index', 'admin.coa.index'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertOk();
        }
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }
}
