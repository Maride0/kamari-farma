<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Satuan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemSellingUnitFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
    }

    public function test_filter_uses_only_default_units_and_combines_filters_in_both_listings(): void
    {
        $pcs = Satuan::where('kode', 'pcs')->sole();
        $jasa = Satuan::where('kode', 'jasa')->sole();
        // A compatibility column and a non-default mapping must not determine filtering.
        Item::whereKey('ITM001')->update(['satuan' => 'jasa']);
        Item::findOrFail('ITM001')->itemUnits()->create(['satuan_id' => $jasa->id, 'factor_to_base' => 2, 'is_default' => false]);
        foreach (['admin.items.index', 'kasir.items.index'] as $route) {
            $services = $this->get(route($route, ['satuan_id' => $jasa->id]))->assertOk();
            $ids = $services->viewData('items')->pluck('id_item')->all();
            $this->assertCount(10, $ids);
            $this->assertCount(10, array_unique($ids));
            $this->assertNotContains('ITM001', $ids);
            $result = $this->get(route($route, ['q' => 'ITM001', 'tipe_item' => 'lainnya', 'is_active' => 1, 'satuan_id' => $pcs->id]))->assertOk();
            $this->assertSame(['ITM001'], $result->viewData('items')->pluck('id_item')->all());
            $this->assertSame((string) $pcs->id, (string) $result->viewData('satuanId'));
            $result->assertSee('Semua Satuan')->assertSee('name="satuan_id"', false);
            $this->get(route($route, ['satuan_id' => $jasa->id, 'q' => 'NO-SUCH-ITEM']))->assertOk()
                ->assertViewHas('items', fn ($items) => $items->isEmpty());
            $this->get(route($route))->assertOk()->assertViewHas('satuanId', null);
        }
    }

    public function test_unit_filter_survives_sorting_and_pagination_and_rejects_invalid_ids(): void
    {
        $tablet = Satuan::where('kode', 'tablet')->sole();
        foreach (['admin.items.index', 'kasir.items.index'] as $route) {
            $params = ['q' => 'OBT', 'tipe_item' => 'obat', 'is_active' => 1, 'satuan_id' => $tablet->id, 'sort' => 'price_desc'];
            $expected = Item::where('id_item', 'like', '%OBT%')->where('tipe_item', 'obat')->where('is_active', true)
                ->whereHas('itemUnits', fn ($q) => $q->where('is_default', true)->where('satuan_id', $tablet->id))
                ->orderByDesc('harga_default')->orderBy('nama_item')->orderBy('id_item')->pluck('id_item');
            foreach ([1, 2] as $page) {
                $response = $this->get(route($route, $params + ['page' => $page]))->assertOk();
                $this->assertSame($expected->slice(($page - 1) * 10, 10)->values()->all(), $response->viewData('items')->pluck('id_item')->all());
                parse_str(parse_url($response->viewData('items')->url(2), PHP_URL_QUERY), $query);
                foreach ($params as $key => $value) {
                    $this->assertSame((string) $value, $query[$key]);
                }
                $response->assertSee('satuan_id='.$tablet->id, false);
                $this->assertStringNotContainsString('name="page"', $response->getContent());
            }
            foreach (['invalid', '999999', '1.5', ['1']] as $invalid) {
                $this->getJson(route($route, ['satuan_id' => $invalid]))->assertUnprocessable()->assertJsonValidationErrors('satuan_id');
            }
        }
    }
}
