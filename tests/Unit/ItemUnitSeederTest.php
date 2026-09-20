<?php

namespace Tests\Unit;

use App\Models\Coa;
use App\Models\Item;
use App\Models\ItemUnit;
use Database\Seeders\ItemUnitSeeder;
use Database\Seeders\SatuanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemUnitSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Coa::create(['kode_akun' => '411', 'nama_akun' => 'Penjualan Obat', 'tipe' => 'revenue']);
        $this->seed(SatuanSeeder::class);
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
