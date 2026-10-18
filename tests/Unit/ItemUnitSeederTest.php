<?php

namespace Tests\Unit;

use App\Models\Coa;
use App\Models\Item;
use App\Models\ItemUnit;
use Database\Seeders\ItemSeeder;
use Database\Seeders\ItemUnitSeeder;
use Database\Seeders\SatuanSeeder;
use App\Services\Kasir\PosCartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemUnitSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Coa::create(['kode_akun' => '411', 'nama_akun' => 'Penjualan Obat', 'tipe' => 'revenue']);
        Coa::create(['kode_akun' => '412', 'nama_akun' => 'Pendapatan Jasa Konsultasi', 'tipe' => 'revenue']);
        Coa::create(['kode_akun' => '413', 'nama_akun' => 'Pendapatan Jasa Laboratorium', 'tipe' => 'revenue']);
        $this->seed(SatuanSeeder::class);
    }

    public function test_seed_items_use_package_defaults_and_base_unit_stock(): void
    {
        (new ItemSeeder())->run();

        $approved = [
            'OBT004' => 'strip',
            'OBT009' => 'strip',
            'OBT010' => 'blister',
            'OBT011' => 'strip',
            'OBT015' => 'strip',
            'OBT017' => 'strip',
            'OBT019' => 'strip',
            'OBT020' => 'strip',
            'OBT023' => 'strip',
            'OBT025' => 'strip',
            'OBT027' => 'strip',
            'OBT032' => 'strip',
            'OBT037' => 'strip',
        ];
        $prices = [
            'OBT004' => 32880, 'OBT009' => 229592, 'OBT010' => 102041,
            'OBT011' => 102041, 'OBT015' => 68028, 'OBT017' => 5669,
            'OBT019' => 5669, 'OBT020' => 5669, 'OBT023' => 7937,
            'OBT025' => 11339, 'OBT027' => 11339, 'OBT032' => 14740,
            'OBT037' => 3402,
        ];

        foreach ($approved as $id => $unit) {
            $item = Item::findOrFail($id);
            $this->assertSame($unit, $item->satuan);
            $this->assertSame($prices[$id], (int) $item->harga_default);
            $baseUnit = in_array($id, ['OBT011', 'OBT023', 'OBT025'], true) ? 'non-tablet' : 'tablet';
            $this->assertSame($baseUnit === 'tablet' ? 500 : 50, (int) $item->stok);
        }

        $deferred = [
            'OBT008' => 'tablet',
            'OBT022' => 'tablet',
            'OBT026' => null,
            'OBT029' => null,
            'OBT034' => 'tablet',
        ];
        foreach ($deferred as $id => $unit) {
            $item = Item::findOrFail($id);
            $this->assertSame($unit, $item->satuan);
        }

        (new ItemUnitSeeder())->run();
        $factors = array_fill_keys(array_keys($approved), 10);
        $factors['OBT009'] = 15;
        $baseUnits = array_fill_keys(array_keys($approved), 'tablet');
        $baseUnits['OBT011'] = 'kapsul';
        $baseUnits['OBT023'] = 'kaplet';
        $baseUnits['OBT025'] = 'kaplet';
        foreach ($approved as $id => $unit) {
            $seededItem = Item::findOrFail($id);
            $baseUnit = $seededItem->itemUnits()->whereHas('satuan', fn ($q) => $q->where('kode', $baseUnits[$id]))->firstOrFail();
            $defaultUnit = $seededItem->itemUnits()->where('is_default', true)->firstOrFail();
            $this->assertSame(1, (int) $baseUnit->factor_to_base);
            $this->assertFalse((bool) $baseUnit->is_default);
            $this->assertSame($unit, $defaultUnit->satuan->kode);
            $this->assertSame($factors[$id], (int) $defaultUnit->factor_to_base);
        }
    }

    public function test_all_tablet_base_medicines_seed_500_without_changing_prices_units_or_factors(): void
    {
        (new ItemSeeder())->run();
        (new ItemUnitSeeder())->run();

        $tabletBase = [
            'OBT002', 'OBT004', 'OBT008', 'OBT009', 'OBT010', 'OBT013',
            'OBT015', 'OBT017', 'OBT018', 'OBT019', 'OBT020', 'OBT022',
            'OBT027', 'OBT032', 'OBT034', 'OBT035', 'OBT037', 'OBT038',
        ];
        $this->assertCount(18, $tabletBase);

        foreach ($tabletBase as $id) {
            $item = Item::findOrFail($id);
            $this->assertSame(500, (int) $item->stok, $id);
            $this->assertNotNull($item->itemUnits()->where('factor_to_base', 1)->whereHas('satuan', fn ($q) => $q->where('kode', 'tablet'))->first(), $id);
        }

        $this->assertSame(5669, (int) Item::findOrFail('OBT020')->harga_default);
        $this->assertSame('strip', Item::findOrFail('OBT020')->satuan);
        $this->assertSame(10, (int) Item::findOrFail('OBT020')->itemUnits()->whereHas('satuan', fn ($q) => $q->where('kode', 'strip'))->value('factor_to_base'));
        $this->assertSame(229592, (int) Item::findOrFail('OBT009')->harga_default);
        $this->assertSame('strip', Item::findOrFail('OBT009')->satuan);
        $this->assertSame(15, (int) Item::findOrFail('OBT009')->itemUnits()->whereHas('satuan', fn ($q) => $q->where('kode', 'strip'))->value('factor_to_base'));

        foreach (['OBT001', 'OBT003', 'OBT005', 'OBT006', 'OBT007', 'OBT011', 'OBT012', 'OBT014', 'OBT016', 'OBT021', 'OBT023', 'OBT024', 'OBT025', 'OBT026', 'OBT028', 'OBT029', 'OBT030', 'OBT031', 'OBT033', 'OBT036'] as $id) {
            $this->assertSame(50, (int) Item::findOrFail($id)->stok, $id);
        }
    }

    public function test_approved_bottled_oils_use_botol_as_base_and_selling_unit(): void
    {
        (new ItemSeeder())->run();
        (new ItemUnitSeeder())->run();

        $items = [
            'OBT005' => ['name' => 'CAP TAWON MINYAK GOSOK CC 20 ML', 'price' => 30613],
            'OBT007' => ['name' => 'CAP LANG MINYAK KAYU PUTIH 60 ML', 'price' => 27212],
            'OBT012' => ['name' => 'CAP TAWON MINYAK GOSOK FF 90 ML', 'price' => 96373],
            'OBT014' => ['name' => 'CAP LANG MINYAK KAYU PUTIH 210 ML', 'price' => 87302],
            'OBT016' => ['name' => 'CAP TAWON MINYAK GOSOK EE 60 ML', 'price' => 63493],
            'OBT031' => ['name' => 'DRAGON MINYAK SEREH 60 ML', 'price' => 19842],
        ];

        foreach ($items as $id => $expected) {
            $item = Item::findOrFail($id);
            $this->assertSame($expected['name'], $item->nama_item);
            $this->assertSame('botol', $item->satuan);
            $this->assertSame($expected['price'], (int) $item->harga_default);
            $this->assertSame(50, (int) $item->stok);

            $base = $item->itemUnits()->where('factor_to_base', 1)->whereHas('satuan', fn ($q) => $q->where('kode', 'botol'))->first();
            $default = $item->itemUnits()->where('is_default', true)->firstOrFail();
            $this->assertNotNull($base);
            $this->assertSame(1, (int) $base->factor_to_base);
            $this->assertSame('botol', $default->satuan->kode);
            $this->assertSame(1, (int) $default->factor_to_base);
        }

        $this->assertDatabaseHas('satuans', ['kode' => 'ml']);
        $syrup = Item::findOrFail('OBT033');
        $this->assertSame('botol', $syrup->satuan);
        $this->assertSame('botol', $syrup->itemUnits()->where('is_default', true)->firstOrFail()->satuan->kode);

        foreach (['OBT003', 'OBT006', 'OBT021', 'OBT024', 'OBT026', 'OBT028', 'OBT029'] as $id) {
            $item = Item::findOrFail($id);
            $this->assertNotSame('botol', $item->satuan, $id);
        }
    }

    public function test_package_default_items_keep_clinical_unit_for_prescriptions_and_price_is_converted(): void
    {
        (new ItemSeeder())->run();
        (new ItemUnitSeeder())->run();

        $amlodipine = Item::findOrFail('OBT020');
        $ardium = Item::findOrFail('OBT009');
        $this->assertSame('tablet', $amlodipine->prescriptionUnitCode());
        $this->assertSame('tablet', $ardium->prescriptionUnitCode());

        $unitInfo = app(PosCartService::class)->prescriptionUnitInfo($amlodipine, 'tablet');
        $this->assertSame('tablet', $unitInfo['unit']);
        $this->assertSame(567, $unitInfo['unit_price']);
        $this->assertSame(1, $unitInfo['factor_to_base']);
    }

    public function test_strip_name_creates_a_strip_package_unit_with_its_factor(): void
    {
        $item = $this->item('OBT-STRIP', 'DRAMAMINE 50 MG STRIP 10 TABLET', 'tablet');

        (new ItemUnitSeeder())->run();

        $strip = $item->itemUnits()->whereHas('satuan', fn ($query) => $query->where('kode', 'strip'))->sole();
        $this->assertSame(10, $strip->factor_to_base);
        $this->assertFalse($strip->is_default);
    }

    public function test_blister_name_creates_blister_and_never_strip(): void
    {
        $item = $this->item('OBT-BLISTER', 'GLUCOPHAGE 500 MG BLISTER 10 TABLET', 'tablet');

        (new ItemUnitSeeder())->run();

        $blister = $item->itemUnits()->whereHas('satuan', fn ($query) => $query->where('kode', 'blister'))->sole();
        $this->assertSame(10, $blister->factor_to_base);
        $this->assertDatabaseMissing('item_units', [
            'id_item' => $item->id_item,
            'satuan_id' => \App\Models\Satuan::where('kode', 'strip')->value('id'),
        ]);
    }

    public function test_isi_gram_tube_does_not_create_a_strip_package(): void
    {
        $item = $this->item('OBT-TUBE', 'BUF ACOMB IOB CREAM ISI 5 GRAM TUBE', 'tube');

        (new ItemUnitSeeder())->run();

        $this->assertSame('tube', $item->itemUnits()->where('is_default', true)->firstOrFail()->satuan->kode);
        $this->assertDatabaseMissing('item_units', [
            'id_item' => $item->id_item,
            'satuan_id' => \App\Models\Satuan::where('kode', 'strip')->value('id'),
        ]);
    }

    public function test_botol_and_ml_names_do_not_create_a_strip_package(): void
    {
        $bottle = $this->item('OBT-BOTOL', 'YUSIMOX 125 MG/5 ML DRY SYRUP 60 ML BOTOL', 'botol');
        $liquid = $this->item('OBT-ML', 'CAP LANG MINYAK KAYU PUTIH 60 ML', 'ml');

        (new ItemUnitSeeder())->run();

        $stripId = \App\Models\Satuan::where('kode', 'strip')->value('id');
        $this->assertDatabaseMissing('item_units', ['id_item' => $bottle->id_item, 'satuan_id' => $stripId]);
        $this->assertDatabaseMissing('item_units', ['id_item' => $liquid->id_item, 'satuan_id' => $stripId]);
    }

    private function item(string $id, string $name, string $unit): Item
    {
        return Item::create([
            'id_item' => $id,
            'nama_item' => $name,
            'tipe_item' => 'obat',
            'satuan' => $unit,
            'harga_default' => 1000,
            'stok' => 50,
            'kode_akun_pendapatan' => '411',
            'is_active' => true,
        ]);
    }
}
