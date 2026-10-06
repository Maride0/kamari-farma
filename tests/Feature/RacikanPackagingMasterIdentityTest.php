<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Item;
use App\Models\Setting;
use App\Services\RacikanReadinessService;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RacikanPackagingMasterIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RacikanPosMasterSeeder::class);
        Item::findOrFail('ITM005')->update(['harga_default' => 500, 'stok' => 20]);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_10_06_040000_normalize_racikan_packaging_master_identity.php');
    }

    private function legacy(): void
    {
        $row = (array) DB::table('items')->where('id_item', 'ITM005')->first();
        $row['id_item'] = 'ITM_PERKAMEN';
        DB::table('items')->insert($row);
        DB::table('item_units')->where('id_item', 'ITM005')->update(['id_item' => 'ITM_PERKAMEN']);
        DB::table('items')->where('id_item', 'ITM005')->delete();
    }

    public function test_command_defaults_to_existing_normal_packaging_and_is_read_only(): void
    {
        $before = Item::find('ITM005')->getAttributes();
        $units = Item::find('ITM005')->itemUnits()->get()->toArray();
        $this->artisan('racikan:check')->expectsOutputToContain('Packaging ITM005')->assertSuccessful();
        $this->assertSame($before, Item::find('ITM005')->getAttributes());
        $this->assertSame($units, Item::find('ITM005')->itemUnits()->get()->toArray());
        $this->assertNull(Item::find('ITM_PERKAMEN'));
    }

    public function test_seeder_rerun_reuses_master_preserving_configured_price_stock_and_units(): void
    {
        $before = Item::find('ITM005')->getAttributes();
        $units = Item::find('ITM005')->itemUnits()->get()->toArray();
        $this->seed(RacikanPosMasterSeeder::class);
        $this->seed(RacikanPosMasterSeeder::class);
        $this->assertSame($before, Item::find('ITM005')->getAttributes());
        $this->assertSame($units, Item::find('ITM005')->itemUnits()->get()->toArray());
        $this->assertSame(1, Item::where('nama_item', 'Kertas Perkamen')->count());
    }

    #[DataProvider('invalidConfigurations')]
    public function test_readiness_rejects_invalid_packaging_configuration(string $case): void
    {
        $item = Item::find('ITM005');
        match ($case) {
            'missing' => $item->delete(),
            'inactive' => $item->update(['is_active' => false]),
            'type' => $item->update(['tipe_item' => 'jasa']),
            'price' => $item->update(['harga_default' => 0]),
            'stock' => $item->update(['stok' => 0]),
            'units' => $item->itemUnits()->delete(),
            'account' => $item->update(['kode_akun_pendapatan' => '415']),
            'inactive account' => Coa::find('416')->update(['status' => 'nonaktif']),
        };
        $check = collect(app(RacikanReadinessService::class)->inspect())->firstWhere('check', 'Packaging ITM005');
        $this->assertSame('FAIL', $check['status']);
        $this->artisan('racikan:check')->assertFailed();
    }

    public static function invalidConfigurations(): array
    {
        return array_map(fn ($case) => [$case], ['missing', 'inactive', 'type', 'price', 'stock', 'units', 'account', 'inactive account']);
    }

    public function test_migration_reuses_existing_master_and_changes_only_needed_revenue_account(): void
    {
        Item::find('ITM005')->update(['kode_akun_pendapatan' => '415']);
        $before = Item::find('ITM005')->getAttributes();
        $units = Item::find('ITM005')->itemUnits()->get()->toArray();
        $this->migration()->up();
        $this->assertSame(array_replace($before, ['kode_akun_pendapatan' => '416']), Item::find('ITM005')->getAttributes());
        $this->assertSame($units, Item::find('ITM005')->itemUnits()->get()->toArray());
        $this->migration()->down();
        $this->assertNotNull(Item::find('ITM005')); // Rollback must never rename an existing normal master.
        $this->migration()->up();
        $this->assertSame(500, Item::find('ITM005')->harga_default);
    }

    public function test_legacy_migration_preserves_purchase_snapshots_units_and_configuration_mapping(): void
    {
        $this->legacy();
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => 'TR-PKG', 'no_transaksi' => 'TR-PKG',
            'tgl_transaksi' => today(), 'subtotal' => 1500, 'total' => 1500, 'status_pembayaran' => 'paid', 'finalized_at' => now()]);
        $id = DB::table('detail_transaksis')->insertGetId(['id_transaksi' => 'TR-PKG', 'id_item' => 'ITM_PERKAMEN',
            'nama_item_snapshot' => 'Kemasan historis', 'satuan_snapshot' => 'lembar', 'qty' => 3, 'harga_satuan' => 500,
            'subtotal' => 1500, 'kode_akun_pendapatan' => '416', 'source' => 'manual', 'stock_factor_snapshot' => 1, 'item_type_snapshot' => 'lainnya']);
        $detail = (array) DB::table('detail_transaksis')->where('id_detail', $id)->first();
        $units = DB::table('item_units')->where('id_item', 'ITM_PERKAMEN')->get()->map(fn ($u) => (array) $u)->all();
        Setting::set('racikan_packaging_mappings', json_encode(['bungkus' => ['id_item' => 'ITM_PERKAMEN', 'unit_code' => 'lembar', 'units_per_output' => 1],
            'other' => ['id_item' => 'OTHER', 'unit_code' => 'box', 'units_per_output' => 2]]));
        $this->migration()->up();
        $this->assertSame(array_replace($detail, ['id_item' => 'ITM005']), (array) DB::table('detail_transaksis')->where('id_detail', $id)->first());
        $this->assertSame(array_map(fn ($u) => array_replace($u, ['id_item' => 'ITM005']), $units), DB::table('item_units')->where('id_item', 'ITM005')->get()->map(fn ($u) => (array) $u)->all());
        $mappings = json_decode(Setting::get('racikan_packaging_mappings'), true);
        $this->assertSame('ITM005', $mappings['bungkus']['id_item']);
        $this->assertSame('OTHER', $mappings['other']['id_item']);
        $this->assertSame(20, Item::find('ITM005')->stok);
        $this->assertSame(500, Item::find('ITM005')->harga_default);
        $this->assertNull(Item::find('ITM_PERKAMEN'));
        $this->migration()->up();
        $this->assertDatabaseCount('detail_transaksis', 1);
    }

    public function test_conflicting_master_ids_abort_without_merging_or_changing_either_item(): void
    {
        $row = (array) DB::table('items')->where('id_item', 'ITM005')->first();
        $row['id_item'] = 'ITM_PERKAMEN';
        DB::table('items')->insert($row);
        $before = Item::orderBy('id_item')->get()->toArray();
        try {
            $this->migration()->up();
            $this->fail('Two packaging masters require explicit conflict resolution.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('tidak digabungkan', $exception->getMessage());
        }
        $this->assertSame($before, Item::orderBy('id_item')->get()->toArray());
    }
}
