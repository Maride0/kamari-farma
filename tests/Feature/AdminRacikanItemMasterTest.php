<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Item;
use App\Models\Satuan;
use App\Models\User;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminRacikanItemMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RacikanPosMasterSeeder::class);
        foreach (['411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi'] as $code => $name) {
            Coa::create(['kode_akun' => (string) $code, 'nama_akun' => $name, 'tipe' => 'pendapatan']);
        }
        Satuan::firstOrCreate(['kode' => 'layanan'], ['nama' => 'Layanan']);
        Satuan::firstOrCreate(['kode' => 'unit'], ['nama' => 'Unit']);
        Satuan::firstOrCreate(['kode' => 'tablet'], ['nama' => 'Tablet']);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]));
    }

    private function payload(array $values = []): array
    {
        return array_merge(['nama_item' => 'Jasa Racik', 'tipe_item' => 'jasa', 'harga_default' => '7.500', 'is_active' => 1], $values);
    }

    public function test_fee_is_in_unfiltered_and_jasa_lists_and_editable(): void
    {
        $this->get(route('admin.items.index'))->assertOk()->assertSee('JSA010')->assertDontSee('Atur harga Jasa Racik');
        $this->get(route('admin.items.index', ['tipe_item' => 'jasa', 'q' => 'JSA010']))->assertOk()->assertSee('JSA010');
        $this->get(route('admin.items.edit', 'JSA010'))->assertOk()->assertSee('name="harga_default"', false)
            ->assertSee('Item jasa tidak menggunakan stok')
            ->assertDontSee('name="stok"', false)->assertSee('Satuan layanan: JASA');
    }

    public function test_normal_filters_and_search_have_no_dedicated_fee_shortcut(): void
    {
        $this->get(route('admin.items.index', ['tipe_item' => 'obat']))->assertOk()
            ->assertDontSee('JSA010')->assertDontSee('Atur harga Jasa Racik');
        $this->get(route('admin.items.index', ['q' => 'JSA010']))->assertOk()
            ->assertSee(route('admin.items.edit', 'JSA010'), false)->assertDontSee('Atur harga Jasa Racik');
    }

    public function test_positive_price_update_without_stock_or_unit_preserves_identity_account_and_units(): void
    {
        $fee = Item::findOrFail('JSA010');
        $units = $fee->itemUnits()->get()->toArray();
        $this->put(route('admin.items.update', $fee), $this->payload())->assertSessionHasNoErrors()->assertRedirect(route('admin.items.index'));
        $fee->refresh();
        $this->assertSame(7500, $fee->harga_default);
        $this->assertSame('jasa', $fee->tipe_item);
        $this->assertSame('415', $fee->kode_akun_pendapatan);
        $this->assertSame('jasa', $fee->satuan);
        $this->assertSame('jasa', $fee->sellingUnit()->satuan->kode);
        $this->assertSame(0, $fee->stok);
        $this->assertSame($units, $fee->itemUnits()->get()->toArray());
    }

    #[DataProvider('invalidFeeChanges')]
    public function test_crafted_requests_cannot_change_fee_identity_type_account_or_use_zero_price(array $change, string $field): void
    {
        $before = Item::find('JSA010')->toArray();
        $this->put(route('admin.items.update', 'JSA010'), $this->payload($change))->assertSessionHasErrors($field);
        $this->assertSame($before, Item::find('JSA010')->toArray());
        $this->assertNull(Item::find('JSA001'));
    }

    public static function invalidFeeChanges(): array
    {
        return [
            [['tipe_item' => 'obat'], 'tipe_item'], [['tipe_item' => 'lainnya'], 'tipe_item'],
            [['id_item' => 'JSA001'], 'id_item'], [['kode_akun_pendapatan' => '412'], 'kode_akun_pendapatan'],
            [['harga_default' => 0], 'harga_default'],
        ];
    }

    public function test_crafted_stock_and_unit_fields_do_not_reconfigure_fee(): void
    {
        $units = Item::find('JSA010')->itemUnits()->get()->toArray();
        $this->put(route('admin.items.update', 'JSA010'), $this->payload(['stok' => 999, 'satuan' => 'tablet', 'satuan_utama' => 'tablet']))->assertSessionHasNoErrors();
        $this->assertSame(0, Item::find('JSA010')->stok);
        $this->assertSame($units, Item::find('JSA010')->itemUnits()->get()->toArray());
    }

    public function test_invalid_revenue_account_blocks_save_without_price_change(): void
    {
        Coa::find('415')->update(['status' => 'nonaktif']);
        $this->put(route('admin.items.update', 'JSA010'), $this->payload())->assertSessionHasErrors('harga_default');
        $this->assertSame(10000, Item::find('JSA010')->harga_default);
    }

    public function test_packaging_is_visible_and_price_stock_unit_account_manageable(): void
    {
        $this->get(route('admin.items.index', ['tipe_item' => 'lainnya']))->assertOk()->assertSee('ITM005');
        $this->get(route('admin.items.edit', 'ITM005'))->assertOk()->assertSee('LEMBAR')->assertSee('name="stok"', false);
        $this->put(route('admin.items.update', 'ITM005'), [
            'nama_item' => 'Kertas Perkamen', 'tipe_item' => 'lainnya', 'harga_default' => 300, 'stok' => 100,
            'satuan_utama' => 'lembar', 'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $item = Item::find('ITM005');
        $this->assertSame(300, $item->harga_default);
        $this->assertSame(100, $item->stok);
        $this->assertSame('416', $item->kode_akun_pendapatan);
        $this->assertSame('lembar', $item->sellingUnit()->satuan->kode);
    }

    public function test_ordinary_medicine_and_material_create_update_use_separate_accounts(): void
    {
        foreach (['obat', 'lainnya'] as $type) {
            $payload = ['nama_item' => 'Ordinary '.$type, 'tipe_item' => $type, 'harga_default' => 1000, 'stok' => 10, 'satuan_utama' => 'tablet', 'is_active' => 1];
            $this->post(route('admin.items.store'), $payload)->assertSessionHasNoErrors();
            $item = Item::where('nama_item', $payload['nama_item'])->firstOrFail();
            $payload['harga_default'] = 2000;
            $payload['stok'] = 20;
            $this->put(route('admin.items.update', $item), $payload)->assertSessionHasNoErrors();
            $this->assertSame(2000, $item->refresh()->harga_default);
            $this->assertSame(20, $item->stok);
            $this->assertSame($type === 'lainnya' ? '417' : '411', $item->kode_akun_pendapatan);
        }
    }

    public function test_jasa_price_edits_normalize_service_units_without_stock_or_unit_payload(): void
    {
        foreach (['JSA001', 'JSA_OTHER'] as $id) {
            $item = Item::create(['id_item' => $id, 'nama_item' => 'Service '.$id, 'tipe_item' => 'jasa', 'satuan' => 'layanan', 'harga_default' => 100000, 'stok' => 0, 'kode_akun_pendapatan' => '412']);
            \App\Models\ItemUnit::create(['id_item' => $id, 'satuan_id' => Satuan::where('kode', 'layanan')->firstOrFail()->id, 'factor_to_base' => 1, 'is_default' => true]);
            $this->put(route('admin.items.update', $item), ['nama_item' => $item->nama_item, 'tipe_item' => 'jasa', 'harga_default' => 110000, 'is_active' => 1])->assertSessionHasNoErrors();
            $this->assertSame(110000, $item->refresh()->harga_default);
            $this->assertSame('412', $item->kode_akun_pendapatan);
            $this->assertSame('jasa', $item->satuan);
            $this->assertSame(1, $item->itemUnits()->count());
            $this->assertSame('jasa', $item->sellingUnit()->satuan->kode);
            $this->assertSame(1, $item->sellingUnit()->factor_to_base);
            $this->assertSame(0, $item->stok);
        }
    }

    public function test_consultation_remains_a_separate_master_with_existing_update_behavior(): void
    {
        $consultation = Item::create(['id_item' => 'JSA001', 'nama_item' => 'Konsultasi', 'tipe_item' => 'jasa', 'harga_default' => 100000, 'stok' => 0, 'kode_akun_pendapatan' => '412']);
        $this->put(route('admin.items.update', $consultation), ['nama_item' => 'Konsultasi', 'tipe_item' => 'jasa', 'harga_default' => 110000, 'satuan_utama' => 'unit', 'is_active' => 1])->assertSessionHasNoErrors();
        $this->put(route('admin.items.update', 'JSA010'), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(110000, $consultation->refresh()->harga_default);
        $this->assertSame('412', $consultation->kode_akun_pendapatan);
        $this->assertSame('415', Item::find('JSA010')->kode_akun_pendapatan);
    }
}
