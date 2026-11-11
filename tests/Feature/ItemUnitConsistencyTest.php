<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemUnitConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_master_item_displays_the_same_authoritative_service_unit_used_by_pos(): void
    {
        $cart = app(PosCartService::class);
        foreach (array_map(fn ($n) => sprintf('JSA%03d', $n), range(1, 10)) as $id) {
            $item = Item::findOrFail($id);
            $this->assertSame('jasa', $item->sellingUnitCode());
            $this->assertSame('jasa', $cart->defaultUnitInfo($item)['unit']);
            $this->assertCount(1, $item->itemUnits);
            $this->assertSame(1, $item->itemUnits->sole()->factor_to_base);
            $this->assertTrue($item->itemUnits->sole()->is_default);
        }
        $fee = Item::findOrFail('JSA010');
        $this->assertSame('jasa', $fee->sellingUnitCode());
        $this->assertSame('jasa', $cart->defaultUnitInfo($fee)['unit']);

        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.items.index', ['q' => 'JSA006']))
            ->assertOk()->assertSee('LAB: CEK KOLESTEROL')->assertSee('jasa');
        $this->get(route('admin.items.edit', 'JSA006'))->assertOk()->assertSee('Satuan layanan: JASA');

        $this->post(route('admin.items.store'), [
            'nama_item' => 'Konsultasi Spesialis', 'tipe_item' => 'jasa',
            'satuan_utama' => 'unit', 'harga_default' => 50000, 'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $created = Item::where('nama_item', 'Konsultasi Spesialis')->firstOrFail();
        $this->assertSame('jasa', $created->satuan);
        $this->assertSame('jasa', $created->sellingUnitCode());

        $before = $created->only(['harga_default', 'kode_akun_pendapatan', 'stok']);
        $this->put(route('admin.items.update', $created), [
            'nama_item' => $created->nama_item, 'tipe_item' => 'jasa',
            'harga_default' => $created->harga_default, 'is_active' => 1,
            'satuan_utama' => 'layanan',
        ])->assertSessionHasNoErrors();
        $this->assertSame('jasa', $created->fresh()->sellingUnitCode());
        $this->assertSame($before, $created->fresh()->only(array_keys($before)));
    }

    public function test_physical_master_units_and_legacy_service_fallback_remain_safe(): void
    {
        $cart = app(PosCartService::class);
        foreach (['OBT039' => 'tablet', 'ITM001' => 'pcs', 'ITM005' => 'lembar'] as $id => $unit) {
            $item = Item::findOrFail($id);
            $this->assertSame($unit, $item->sellingUnitCode());
            $this->assertSame($unit, $cart->defaultUnitInfo($item)['unit']);
        }

        $legacy = Item::create([
            'id_item' => 'JSA-LEGACY-UNIT', 'nama_item' => 'Layanan Lama', 'tipe_item' => 'jasa',
            'satuan' => null, 'harga_default' => 1000, 'stok' => 0,
            'kode_akun_pendapatan' => '412', 'is_active' => true,
        ]);
        $this->assertNull($legacy->sellingUnitCode());
        $this->assertSame('jasa', $cart->defaultUnitInfo($legacy)['unit']);
        $this->assertSame('jasa', $cart->resolveUnitInfo($legacy, 'jasa')['unit']);
    }
}
