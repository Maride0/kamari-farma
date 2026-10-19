<?php

namespace Tests\Feature;

use App\Models\Kasir;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class PosCurrencyFormattingTest extends TestCase
{
    use RefreshDatabase;

    public function test_reusable_currency_display_preserves_existing_indonesian_style(): void
    {
        foreach ([0 => 'Rp 0', 1 => 'Rp 1', 1000 => 'Rp 1.000', 292338 => 'Rp 292.338', 300000 => 'Rp 300.000'] as $amount => $expected) {
            $this->assertSame($expected, trim(Blade::render('<x-rupiah :amount="$amount" />', compact('amount'))));
        }
    }

    public function test_cashier_ui_uses_separate_formatted_and_raw_amount_fields(): void
    {
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        Kasir::create(['id_kasir' => 'KS-CURRENCY', 'user_id' => $user->id, 'shift_jaga' => 1]);
        $response = $this->actingAs($user)->get(route('kasir.pos.index'));
        $response->assertOk()->assertSee('Rp 0')->assertSee('js/pos-rupiah.js', false)
            ->assertSee('inputmode="numeric"', false)
            ->assertSee('id="cash-amount-raw" name="cash_amount"', false)
            ->assertSee('JSON.stringify({ cash_amount: rawAmount })', false);
        $this->assertMatchesRegularExpression('/id="cash-amount"\s+type="text"/', $response->getContent());
        $this->assertSame(1, substr_count($response->getContent(), 'id="cash-amount-raw"'));
    }
}
