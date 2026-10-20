<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FinancialRouteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function cashierFinancialRoutes(): array
    {
        return [
            'transaction finalization' => ['/kasir/transaksi/TRX-NOT-FOUND/finalize'],
            'cash payment' => ['/kasir/transaksi/TRX-NOT-FOUND/pay-cash'],
        ];
    }

    #[DataProvider('cashierFinancialRoutes')]
    public function test_guests_cannot_access_cashier_financial_operations(string $uri): void
    {
        $this->post($uri)->assertRedirect(route('login'));
    }

    #[DataProvider('cashierFinancialRoutes')]
    public function test_doctors_cannot_execute_cashier_financial_operations(string $uri): void
    {
        $doctor = User::factory()->create([
            'role' => 'dokter',
            'status' => 'active',
        ]);

        $this->actingAs($doctor)->post($uri)->assertForbidden();
    }

    #[DataProvider('cashierFinancialRoutes')]
    public function test_authorized_cashiers_reach_the_financial_controller_boundary(string $uri): void
    {
        $cashier = User::factory()->create([
            'role' => 'kasir',
            'status' => 'active',
        ]);

        $this->actingAs($cashier)->post($uri, ['cash_amount' => 1])->assertNotFound();
    }

    public function test_duplicate_public_financial_api_routes_are_unavailable(): void
    {
        $this->post('/api/kasir/transaksi/TRX-NOT-FOUND/finalize')->assertNotFound();
        $this->post('/api/kasir/transaksi/TRX-NOT-FOUND/pay-cash')->assertNotFound();
    }
}
