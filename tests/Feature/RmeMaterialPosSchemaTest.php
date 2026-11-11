<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\RmeLayananMaterial;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\RmeLayananMaterialService;
use App\Services\RmeService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RmeMaterialPosSchemaTest extends TestCase
{
    use RefreshDatabase;

    private RmeLayanan $service;

    private Dokter $doctor;

    protected function setUp(): void
    {
        parent::setUp();
        Coa::create(['kode_akun' => 'M1-REV', 'nama_akun' => 'Material schema revenue', 'tipe' => 'pendapatan']);
        Item::create(['id_item' => 'M1-ITEM', 'nama_item' => 'Material', 'tipe_item' => 'lainnya',
            'satuan' => 'lembar', 'harga_default' => 1000, 'stok' => 100, 'is_active' => true, 'kode_akun_pendapatan' => 'M1-REV']);
        $unit = Satuan::firstOrCreate(['kode' => 'lembar'], ['nama' => 'Lembar']);
        ItemUnit::create(['id_item' => 'M1-ITEM', 'satuan_id' => $unit->id, 'factor_to_base' => 1, 'is_default' => true]);
        foreach (['TRX-M1-A', 'TRX-M1-B'] as $id) {
            TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id, 'tgl_transaksi' => today(),
                'subtotal' => 0, 'diskon' => 0, 'total' => 0]);
        }
        $this->doctor = Dokter::create(['id_dokter' => 'DR-M1', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id, 'spesialisasi' => 'umum']);
        Pasien::create(['id_pasien' => 'PS-M1', 'no_rm' => 'RM-M1', 'nama_pasien' => 'Schema patient', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        Rme::create(['id_rme' => 'RME-M1', 'id_pasien' => 'PS-M1', 'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => today(), 'status_rme' => Rme::STATUS_CLAIMED, 'keluhan' => 'Keluhan', 'diagnosis_text' => 'Diagnosis']);
        $this->service = RmeLayanan::create(['id_rme' => 'RME-M1', 'nama_layanan' => 'Treatment', 'jenis_layanan' => 'tindakan', 'qty' => 1, 'tarif' => 1000]);
    }

    public function test_legacy_and_manual_details_leave_material_provenance_and_snapshots_null(): void
    {
        foreach ([[], ['source' => 'manual']] as $attributes) {
            $detail = $this->detail($attributes)->refresh();
            foreach (['rme_layanan_material_id', 'stock_factor_snapshot', 'item_type_snapshot', 'billing_resolution'] as $column) {
                $this->assertNull($detail->{$column});
            }
        }
    }

    public function test_valid_material_reference_supports_normalized_and_inverse_navigation(): void
    {
        $material = $this->material();
        $detail = $this->detail(['rme_layanan_material_id' => $material->id]);
        $this->assertSame($material->id, $detail->rmeLayananMaterial->id);
        $this->assertSame($this->service->id, $detail->rmeLayananMaterial->rmeLayanan->id);
        $this->assertSame('RME-M1', $detail->rmeLayananMaterial->rmeLayanan->rme->id_rme);
        $this->assertSame($detail->id_detail, $material->detailTransaksis()->sole()->id_detail);
        $this->assertNull($detail->refresh()->rme_layanan_id);
    }

    public function test_nonexistent_material_reference_is_rejected(): void
    {
        $this->expectException(QueryException::class);
        $this->detail(['rme_layanan_material_id' => 999999]);
    }

    public function test_same_source_cannot_repeat_inside_one_transaction(): void
    {
        $material = $this->material();
        $this->detail(['rme_layanan_material_id' => $material->id]);
        $this->expectException(QueryException::class);
        $this->detail(['rme_layanan_material_id' => $material->id]);
    }

    public function test_same_source_can_be_referenced_in_different_transactions(): void
    {
        $material = $this->material();
        foreach (['TRX-M1-A', 'TRX-M1-B'] as $id) {
            $this->detail(['id_transaksi' => $id, 'rme_layanan_material_id' => $material->id]);
        }
        $this->assertSame(2, $material->detailTransaksis()->count());
    }

    public function test_distinct_sources_sharing_an_item_remain_separate_from_parent_service(): void
    {
        $parent = $this->detail(['rme_layanan_id' => $this->service->id]);
        foreach ([$this->material(), $this->material()] as $material) {
            $this->assertNull($this->detail(['rme_layanan_material_id' => $material->id])->refresh()->rme_layanan_id);
        }
        $this->assertSame(3, DetailTransaksi::where('id_item', 'M1-ITEM')->count());
        $this->assertNull($parent->refresh()->rme_layanan_material_id);
    }

    public function test_service_details_and_existing_service_uniqueness_remain_valid(): void
    {
        $detail = $this->detail(['rme_layanan_id' => $this->service->id]);
        $this->assertNull($detail->refresh()->rme_layanan_material_id);
        $this->assertTrue(Schema::hasIndex('detail_transaksis', 'detail_transaksi_rme_layanan_unique'));
        $this->expectException(QueryException::class);
        $this->detail(['rme_layanan_id' => $this->service->id]);
    }

    public function test_ordinary_prescription_detail_remains_valid(): void
    {
        EResep::create(['id_eresep' => 'ER-M1', 'tgl_eresep' => today()]);
        $source = EResepItem::create(['id_eresep' => 'ER-M1', 'id_item' => 'M1-ITEM', 'qty' => 1]);
        $detail = $this->detail(['source' => 'eresep', 'eresep_item_id' => $source->id]);
        $this->assertSame($source->id, $detail->eResepItem->id);
        $this->assertNull($detail->refresh()->rme_layanan_material_id);
    }

    public function test_racikan_detail_remains_valid(): void
    {
        EResep::create(['id_eresep' => 'ER-M1', 'tgl_eresep' => today()]);
        EResepRacikan::create(['id_racikan' => 'RAC-M1', 'id_eresep' => 'ER-M1', 'nama_racikan' => 'Racikan', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'bungkus']);
        $source = EResepRacikanIngredient::create(['id_racikan' => 'RAC-M1', 'id_item' => 'M1-ITEM', 'nama_item_snapshot' => 'Material', 'satuan_snapshot' => 'lembar', 'qty' => 1]);
        $detail = $this->detail(['source' => 'eresep', 'racikan_component_type' => 'ingredient', 'e_resep_racikan_ingredient_id' => $source->id]);
        $this->assertSame($source->id, $detail->racikanIngredient->id);
        $this->assertNull($detail->refresh()->rme_layanan_material_id);
    }

    public function test_referenced_material_deletion_is_restricted(): void
    {
        $material = $this->material();
        $this->detail(['rme_layanan_material_id' => $material->id]);
        $this->expectException(QueryException::class);
        $material->delete();
    }

    public function test_parent_cascade_cannot_destroy_a_referenced_material(): void
    {
        $material = $this->material();
        $this->detail(['rme_layanan_material_id' => $material->id]);
        try {
            $this->service->delete();
            $this->fail('Referenced child must prevent the parent cascade.');
        } catch (QueryException) {
            $this->assertNotNull($this->service->fresh());
            $this->assertNotNull($material->fresh());
            $this->assertSame(1, DetailTransaksi::count());
        }
    }

    public function test_unreferenced_material_can_be_deleted_through_clinical_service(): void
    {
        $material = $this->material();
        app(RmeLayananMaterialService::class)->delete($material, $this->doctor);
        $this->assertNull($material->fresh());
        $this->assertNotNull($this->service->fresh());
    }

    public function test_unreferenced_parent_deletion_still_cascades_materials(): void
    {
        $material = $this->material();
        $this->service->delete();
        $this->assertNull($material->fresh());
    }

    public function test_claimed_material_save_recreates_ids_but_finalization_freezes_them(): void
    {
        $clinical = app(RmeLayananMaterialService::class);
        $rows = [['id_item' => 'M1-ITEM', 'qty' => '1']];
        $first = $clinical->replaceMaterials($this->service, $this->doctor, $rows)[0];
        $second = $clinical->replaceMaterials($this->service, $this->doctor, $rows)[0];
        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($first->fresh());
        app(RmeService::class)->finalize($this->service->rme, $this->doctor);
        $before = $second->fresh()->getAttributes();
        foreach (['replace', 'delete'] as $operation) {
            try {
                $operation === 'replace' ? $clinical->replaceMaterials($this->service, $this->doctor, $rows) : $clinical->delete($second, $this->doctor);
                $this->fail('Final RME must reject material editing.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('materials', $exception->errors());
            }
        }
        $this->assertSame($before, $second->fresh()->getAttributes());
        $this->assertSame(100, Item::findOrFail('M1-ITEM')->stok);
        $this->assertSame(0, DetailTransaksi::count());
    }

    public function test_fractional_lembar_is_rejected_without_replacing_saved_materials(): void
    {
        $clinical = app(RmeLayananMaterialService::class);
        $saved = $clinical->replaceMaterials($this->service, $this->doctor, [['id_item' => 'M1-ITEM', 'qty' => '1']])[0];
        $before = $saved->getAttributes();
        try {
            $clinical->replaceMaterials($this->service, $this->doctor, [['id_item' => 'M1-ITEM', 'qty' => '0.500']]);
            $this->fail('Fractional LEMBAR must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('materials.0.qty', $exception->errors());
            $this->assertStringContainsString('LEMBAR', $exception->errors()['materials.0.qty'][0]);
        }
        $this->assertSame($before, $saved->fresh()->getAttributes());
        $this->assertSame(1, $this->service->materials()->count());
        $this->assertSame(100, Item::findOrFail('M1-ITEM')->stok);
        $this->assertSame(0, DetailTransaksi::count());
    }

    public function test_measured_material_units_preserve_decimal_quantities(): void
    {
        $unit = Satuan::firstOrCreate(['kode' => 'ml'], ['nama' => 'mL']);
        Item::findOrFail('M1-ITEM')->update(['satuan' => 'ml']);
        ItemUnit::where('id_item', 'M1-ITEM')->update(['satuan_id' => $unit->id]);
        $saved = app(RmeLayananMaterialService::class)->replaceMaterials($this->service, $this->doctor,
            [['id_item' => 'M1-ITEM', 'qty' => '0.500']])[0];
        $this->assertSame('0.500', $saved->fresh()->qty);
        $this->assertSame('ml', $saved->satuan_snapshot);
        $this->assertSame(100, Item::findOrFail('M1-ITEM')->stok);
        $this->assertSame(0, DetailTransaksi::count());
    }

    public function test_rollback_and_reapply_preserve_existing_rows_and_constraints(): void
    {
        $material = $this->material();
        $detail = $this->detail(['rme_layanan_material_id' => $material->id]);
        $columns = Schema::getColumnListing('detail_transaksis');
        $migration = require database_path('migrations/2026_10_06_020000_add_rme_material_pos_provenance.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('detail_transaksis', 'rme_layanan_material_id'));
        $this->assertFalse(Schema::hasIndex('detail_transaksis', 'detail_rme_material_unique'));
        $this->assertEqualsCanonicalizing(array_diff($columns, ['rme_layanan_material_id']), Schema::getColumnListing('detail_transaksis'));
        foreach (['detail_transaksi_rme_layanan_unique', 'detail_racikan_ingredient_unique', 'detail_racikan_packaging_unique', 'detail_racikan_fee_unique'] as $index) {
            $this->assertTrue(Schema::hasIndex('detail_transaksis', $index));
        }
        $this->assertSame('M1-ITEM', $detail->refresh()->id_item);
        $this->assertNotNull($material->fresh());
        $migration->up();
        $this->assertNull($detail->refresh()->rme_layanan_material_id);
        $this->assertTrue(Schema::hasIndex('detail_transaksis', 'detail_rme_material_unique'));
        $detail->update(['rme_layanan_material_id' => $material->id]);
        $this->assertSame($material->id, $detail->refresh()->rmeLayananMaterial->id);
        $this->expectException(QueryException::class);
        $material->delete();
    }

    private function material(): RmeLayananMaterial
    {
        return $this->service->materials()->create(['id_item' => 'M1-ITEM', 'nama_item_snapshot' => 'Clinical material', 'qty' => '0.500', 'satuan_snapshot' => 'lembar', 'urutan' => 1]);
    }

    private function detail(array $attributes = []): DetailTransaksi
    {
        return DetailTransaksi::create(array_merge(['id_transaksi' => 'TRX-M1-A', 'id_item' => 'M1-ITEM', 'qty' => 1,
            'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => 'M1-REV', 'source' => 'manual'], $attributes));
    }
}
