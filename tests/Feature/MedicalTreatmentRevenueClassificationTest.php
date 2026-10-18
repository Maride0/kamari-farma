<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Item;
use App\Models\DetailTransaksi;
use App\Models\JurnalEntry;
use App\Models\TransaksiPenjualan;
use App\Services\Kasir\ItemService;
use Database\Seeders\CoaSeeder;
use Database\Seeders\ItemSeeder;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MedicalTreatmentRevenueClassificationTest extends TestCase
{
    use RefreshDatabase;

    private function masters(): void
    {
        (new CoaSeeder())->run();
        (new ItemSeeder())->run();
        (new RacikanPosMasterSeeder())->run();
    }

    private function upgrade(): void
    {
        (require database_path('migrations/2026_10_12_020000_classify_medical_treatment_revenue.php'))->up();
    }

    public function test_seeded_master_accounts_use_the_audited_classification(): void
    {
        $this->masters();
        foreach (['JSA001' => '412', 'JSA002' => '418', 'JSA003' => '418', 'JSA004' => '418',
            'JSA005' => '413', 'JSA006' => '413', 'JSA007' => '413', 'JSA008' => '412',
            'JSA009' => '412', 'JSA010' => '415', 'ITM005' => '416', 'OBT001' => '411'] as $id => $code) {
            $this->assertSame($code, Item::findOrFail($id)->kode_akun_pendapatan);
        }
        $this->assertDatabaseHas('coas', ['kode_akun' => '418', 'nama_akun' => 'Pendapatan Tindakan Medis', 'tipe' => 'pendapatan', 'status' => 'aktif']);
        $this->assertDatabaseHas('coas', ['kode_akun' => '413', 'nama_akun' => 'Pendapatan Jasa Laboratorium']);
        $this->assertSame('K', Coa::findOrFail('418')->normalBalance());
        $generic = app(ItemService::class)->create(['nama_item' => 'Generic jasa', 'tipe_item' => 'jasa', 'harga_default' => 10000], true, true);
        $this->assertSame('412', $generic->kode_akun_pendapatan);
        $treatment = Item::findOrFail('JSA002');
        app(ItemService::class)->update($treatment, ['nama_item' => $treatment->nama_item, 'tipe_item' => 'jasa', 'harga_default' => 40000], true);
        $this->assertSame('418', $treatment->fresh()->kode_akun_pendapatan);
    }

    public function test_upgrade_changes_only_three_master_accounts_and_preserves_all_history(): void
    {
        $this->masters();
        DB::table('items')->whereIn('id_item', ['JSA002', 'JSA003', 'JSA004'])->update(['kode_akun_pendapatan' => '412']);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'HIST-TREATMENT', 'no_transaksi' => 'HIST-TREATMENT', 'tgl_transaksi' => today(), 'subtotal' => 35000, 'total' => 35000, 'diskon' => 0, 'status_pembayaran' => 'paid']);
        DB::table('transaksi_penjualans')->where('id_transaksi', $trx->id_transaksi)->update(['finalized_at' => now()]);
        DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'JSA002', 'nama_item_snapshot' => 'TINDAKAN: NEBULIZER', 'qty' => 1, 'harga_satuan' => 35000, 'subtotal' => 35000, 'kode_akun_pendapatan' => '412', 'source' => 'manual']);
        DB::table('pembayarans')->insert(['id_pembayaran' => 'HIST-PAY', 'id_transaksi' => $trx->id_transaksi, 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 35000, 'net_amount' => 35000]);
        foreach (['111' => 'D', '412' => 'K'] as $code => $side) {
            JurnalEntry::create(['tgl_jurnal' => today(), 'ref_type' => 'payment', 'ref_id' => 'HIST-PAY', 'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => 35000]);
        }
        $before = $this->snapshot();
        $this->upgrade();
        $expected = $before;
        foreach ($expected['items'] as &$row) {
            if (in_array($row['id_item'], ['JSA002', 'JSA003', 'JSA004'], true)) {
                $row['kode_akun_pendapatan'] = '418';
            }
        }
        unset($row);
        $this->assertSame($expected, $this->snapshot());
        $this->upgrade();
        $this->assertSame($expected, $this->snapshot());
        (require database_path('migrations/2026_10_12_020000_classify_medical_treatment_revenue.php'))->down();
        $this->assertSame($expected, $this->snapshot());
    }

    public function test_upgrade_and_reseeding_preserve_custom_lab_and_immunization_accounts(): void
    {
        $this->masters();
        foreach (['JSA002', 'JSA005', 'JSA008'] as $id) {
            Item::findOrFail($id)->update(['kode_akun_pendapatan' => '413']);
        }
        Item::findOrFail('JSA003')->update(['nama_item' => 'Different custom service', 'kode_akun_pendapatan' => '412']);
        Item::findOrFail('JSA004')->update(['tipe_item' => 'lainnya', 'kode_akun_pendapatan' => '412']);
        Item::create(['id_item' => 'JSA099', 'nama_item' => 'TINDAKAN: NEBULIZER', 'tipe_item' => 'jasa', 'harga_default' => 1000, 'kode_akun_pendapatan' => '412']);
        $before = $this->snapshot();
        $this->upgrade();
        $this->assertSame($before, $this->snapshot());
        (new ItemSeeder())->run();
        (new ItemSeeder())->run();
        foreach (['JSA002', 'JSA005', 'JSA008'] as $id) {
            $this->assertSame('413', Item::findOrFail($id)->kode_akun_pendapatan);
        }
        $this->assertSame('412', Item::findOrFail('JSA099')->kode_akun_pendapatan);
        $this->assertSame('Different custom service', Item::findOrFail('JSA003')->nama_item);
        $this->assertSame('412', Item::findOrFail('JSA003')->kode_akun_pendapatan);
        $this->assertSame('lainnya', Item::findOrFail('JSA004')->tipe_item);
        $this->assertSame('412', Item::findOrFail('JSA004')->kode_akun_pendapatan);
    }

    public function test_occupied_fallback_account_aborts_without_item_changes(): void
    {
        $this->masters();
        Item::findOrFail('JSA002')->update(['kode_akun_pendapatan' => '412']);
        Coa::findOrFail('418')->update(['nama_akun' => 'Custom revenue']);
        $before = $this->snapshot();
        try {
            $this->upgrade();
            $this->fail('Occupied fallback code must abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('418', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (Schema::getTables() as $table) {
            $snapshot[$table['name']] = DB::table($table['name'])->get()->map(fn ($row) => (array) $row)->all();
        }
        return $snapshot;
    }
}
