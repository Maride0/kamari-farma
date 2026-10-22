<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Kasir;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use App\Services\RacikanClinicalUnitService;
use App\Services\TransaksiPostingService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ItemSeeder;
use Database\Seeders\ItemUnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MedicineBaseUnitCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED = [
        'OBT003' => ['botol', 35148], 'OBT006' => ['tablet', 28345],
        'OBT021' => ['tablet', 5669], 'OBT024' => ['tablet', 6803],
        'OBT026' => ['tablet', 11339], 'OBT028' => ['tablet', 18141],
        'OBT029' => ['kapsul', 24943],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // RefreshDatabase creates only the isolated test schema, never the live database.
        $this->seed(DatabaseSeeder::class);
    }

    private function assertApprovedMasters(): void
    {
        foreach (self::EXPECTED as $id => [$code, $price]) {
            $item = Item::with('itemUnits.satuan')->findOrFail($id);
            $this->assertSame($code, $item->satuan, $id);
            $this->assertSame($price, $item->harga_default, $id);
            $this->assertSame(1000, $item->stok, $id);
            $this->assertCount(1, $item->itemUnits->where('factor_to_base', 1));
            $this->assertCount(1, $item->itemUnits->where('is_default', true));
            $this->assertSame($code, $item->baseUnit()->satuan->kode);
            $this->assertSame($code, $item->sellingUnit()->satuan->kode);
            $this->assertFalse($item->itemUnits->contains(fn ($unit) => $unit->satuan->kode === 'unit'));
            $expected = [$code => 1];
            if (in_array($id, ['OBT026', 'OBT029'], true)) $expected['strip'] = 10;
            $actual = $item->itemUnits->mapWithKeys(fn ($unit) => [$unit->satuan->kode => $unit->factor_to_base])->all();
            ksort($expected);
            ksort($actual);
            $this->assertSame($expected, $actual);
            $cart = app(PosCartService::class);
            $this->assertSame($price, $cart->defaultUnitInfo($item)['unit_price']);
            $this->assertSame([], $cart->manualUnitOptions($item));
            $this->assertSame($code, $item->prescriptionUnitCode());
            $this->assertSame($code, app(RacikanClinicalUnitService::class)->code($item));
            if (isset($expected['strip'])) $this->assertSame($price * 10, $cart->resolveUnitInfo($item, 'strip')['unit_price']);
        }
    }

    public function test_fresh_seed_and_repeat_seed_reproduce_approved_masters_without_changing_other_items(): void
    {
        $this->assertApprovedMasters();
        $this->assertSame('SHEN NONG SHI FOUR SEASON MEDICATED OIL 40 ML', Item::findOrFail('OBT003')->nama_item);
        $others = Item::whereNotIn('id_item', array_keys(self::EXPECTED))->orderBy('id_item')->get()->toArray();
        $units = ItemUnit::whereNotIn('id_item', array_keys(self::EXPECTED))->orderBy('id')->get()->toArray();
        $this->seed([ItemSeeder::class, ItemUnitSeeder::class]);
        $this->assertApprovedMasters();
        // updated_at is incidental to seeding; compare the master values.
        $stripDates = fn ($rows) => array_map(fn ($row) => array_diff_key($row, array_flip(['created_at', 'updated_at'])), $rows);
        $this->assertSame($stripDates($others), $stripDates(Item::whereNotIn('id_item', array_keys(self::EXPECTED))->orderBy('id_item')->get()->toArray()));
        $this->assertSame($stripDates($units), $stripDates(ItemUnit::whereNotIn('id_item', array_keys(self::EXPECTED))->orderBy('id')->get()->toArray()));
    }

    public function test_targeted_reconciliation_removes_obsolete_unit_and_preserves_existing_stock_and_price(): void
    {
        $legacy = Satuan::where('kode', 'unit')->sole();
        foreach (self::EXPECTED as $id => [$code, $price]) {
            $item = Item::findOrFail($id);
            // Reconstruct the pre-strength legacy master state for this cleanup fixture.
            $item->update(['strength_value' => null, 'strength_unit' => null, 'strength_denominator_unit' => null, 'dose_calculation_enabled' => false]);
            $item->itemUnits()->whereHas('satuan', fn ($q) => $q->where('kode', $code))->delete();
            ItemUnit::create(['id_item' => $id, 'satuan_id' => $legacy->id, 'factor_to_base' => 1, 'is_default' => true]);
            $item->update(['satuan' => null, 'stok' => 37, 'harga_default' => $price + 7]);
            $before = $item->fresh()->getAttributes();
            $this->assertTrue((new ItemUnitSeeder)->syncApprovedMedicineUnits($item));
            $after = $item->fresh()->getAttributes();
            $this->assertSame($before['stok'], $after['stok']);
            $this->assertSame($before['harga_default'], $after['harga_default']);
            $this->assertSame($code, $after['satuan']);
            $this->assertSame(1, $item->itemUnits()->where('factor_to_base', 1)->count());
            $this->assertSame(1, $item->itemUnits()->where('is_default', true)->count());
            $this->assertFalse($item->itemUnits()->where('satuan_id', $legacy->id)->exists());
        }
        // These package factors are explicit even when name inference cannot supply them.
        foreach (['OBT026', 'OBT029'] as $id) {
            $item = Item::findOrFail($id);
            $item->update(['nama_item' => 'Approved medicine without any package wording']);
            $item->itemUnits()->whereHas('satuan', fn ($q) => $q->where('kode', 'strip'))->delete();
            (new ItemUnitSeeder)->run();
            $this->assertSame(10, $item->itemUnits()->whereHas('satuan', fn ($q) => $q->where('kode', 'strip'))->sole()->factor_to_base);
        }
    }

    public function test_admin_pos_and_prescription_search_expose_correct_units_without_new_unit_selectors(): void
    {
        $this->actingAs(User::where('role', 'admin')->sole());
        $this->get(route('admin.items.index'))->assertOk();
        foreach (self::EXPECTED as $id => [$code]) $this->get(route('admin.items.edit', $id))->assertOk();
        foreach (self::EXPECTED as $id => [$code, $price]) {
            $item = Item::findOrFail($id);
            $this->actingAs(User::where('role', 'kasir')->sole())
                ->getJson(route('kasir.pos.items.search', ['q' => $item->nama_item]))->assertOk()
                ->assertJsonPath('items.0.satuan', $code)->assertJsonPath('items.0.harga_default', $price);
            $this->actingAs(User::where('role', 'dokter')->firstOrFail())
                ->getJson(route('dokter.ui.items.search', ['q' => $item->nama_item]))->assertOk()
                ->assertJsonPath('0.satuan', $code)->assertJsonPath('0.racikan_unit', $code);
        }
    }

    public function test_manual_sales_still_deduct_one_base_unit_without_repricing(): void
    {
        $this->actingAs(User::where('role', 'kasir')->sole());
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'UNIT-CLEANUP', 'no_transaksi' => 'UNIT-CLEANUP',
            'id_kasir' => Kasir::sole()->id_kasir, 'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid',
            'subtotal' => 0, 'total' => 0, 'diskon' => 0]);
        foreach (self::EXPECTED as $id => [$code, $price]) {
            $this->post(route('kasir.pos.items.add', $trx->id_transaksi), ['id_item' => $id])->assertSessionHasNoErrors();
            $detail = $trx->detailTransaksis()->where('id_item', $id)->sole();
            $this->assertSame($code, $detail->satuan_snapshot);
            $this->assertSame($price, $detail->harga_satuan);
        }
        app(TransaksiPostingService::class)->finalize($trx->refresh());
        foreach (self::EXPECTED as $id => [$code, $price]) {
            $item = Item::findOrFail($id);
            $this->assertSame(999, $item->stok);
            $this->assertSame($price, $item->harga_default);
        }
    }
}
