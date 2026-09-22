<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\RmeLayananMaterial;
use App\Models\ItemUnit;
use App\Models\Satuan;
use App\Services\RmeLayananMaterialService;
use App\Services\RmeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RmeLayananMaterialTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_can_have_zero_or_multiple_materials_with_clinical_units(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $service = app(RmeLayananMaterialService::class);

        $this->assertCount(0, $service->replaceMaterials($layanan, $doctor, []));
        $syringe = $this->item('MAT-SYRINGE', 'Syringe', 'lainnya', true, 'tablet');
        $solution = $this->item('MAT-SOLUTION', 'Solution', 'lainnya', true, 'ml');

        $rows = $service->replaceMaterials($layanan, $doctor, [
            ['id_item' => $syringe->id_item, 'nama_item_snapshot' => 'Spoofed name', 'qty' => '0.5', 'satuan_snapshot' => 'tablet'],
            ['id_item' => $solution->id_item, 'qty' => '2.500', 'satuan_snapshot' => 'mL'],
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame(1, $rows[0]->urutan);
        $this->assertSame(2, $rows[1]->urutan);
        $this->assertSame('0.500', (string) $rows[0]->qty);
        $this->assertSame('2.500', (string) $rows[1]->qty);
        $this->assertSame('ml', $rows[1]->satuan_snapshot);
        $this->assertSame('Syringe', $rows[0]->nama_item_snapshot);

        $this->expectException(ValidationException::class);
        $service->replaceMaterials($layanan, $doctor, [[
            'id_item' => $syringe->id_item,
            'qty' => '0.1234',
            'satuan_snapshot' => 'unit',
        ]]);
    }

    public function test_only_active_physical_items_are_eligible_and_jasa_is_rejected(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $service = app(RmeLayananMaterialService::class);

        foreach ([
            $this->item('MAT-OBAT', 'Medicine', 'obat'),
            $this->item('MAT-JASA', 'Jasa', 'jasa'),
            $this->item('MAT-INACTIVE', 'Inactive', 'obat', false),
        ] as $item) {
            try {
                $service->replaceMaterials($layanan, $doctor, [[
                    'id_item' => $item->id_item,
                    'qty' => 1,
                    'satuan_snapshot' => 'unit',
                ]]);
                $this->fail('Expected ineligible item to be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('materials.0.id_item', $exception->errors());
            }
        }
    }

    public function test_existing_legacy_obat_material_is_preserved_when_collection_is_replaced(): void
    {
        [$doctor, $layanan] = $this->fixture('RME-LEGACY-MATERIAL');
        $legacy = $this->item('MAT-LEGACY-OBAT', 'Legacy Medicine', 'obat');
        RmeLayananMaterial::create([
            'rme_layanan_id' => $layanan->id,
            'id_item' => $legacy->id_item,
            'nama_item_snapshot' => 'Legacy Snapshot',
            'qty' => '1.000',
            'satuan_snapshot' => 'tablet',
            'urutan' => 1,
        ]);

        $rows = app(RmeLayananMaterialService::class)->replaceMaterials($layanan, $doctor, [[
            'id_item' => $legacy->id_item,
            'qty' => '0.500',
            'satuan_snapshot' => 'tablet',
        ]]);

        $this->assertCount(1, $rows);
        $this->assertSame('Legacy Snapshot', $rows[0]->nama_item_snapshot);
        $this->assertSame('0.500', (string) $rows[0]->qty);
    }

    public function test_material_collections_are_isolated_and_snapshots_survive_item_edits(): void
    {
        [$doctor, $first] = $this->fixture('RME-MATERIAL-A');
        [, $second] = $this->fixture('RME-MATERIAL-B', $doctor);
        $item = $this->item('MAT-GAUZE', 'Gauze', 'lainnya', true, 'lembar');
        $service = app(RmeLayananMaterialService::class);

        $service->replaceMaterials($first, $doctor, [[
            'id_item' => $item->id_item,
            'qty' => 1,
            'satuan_snapshot' => 'lembar',
        ]]);
        $service->replaceMaterials($second, $doctor, [[
            'id_item' => $item->id_item,
            'qty' => 2,
            'satuan_snapshot' => 'lembar',
        ]]);

        $item->update(['nama_item' => 'Gauze Baru']);
        $ml = Satuan::firstOrCreate(['kode' => 'ml'], ['nama' => 'Mililiter']);
        ItemUnit::where('id_item', $item->id_item)->update(['is_default' => false]);
        ItemUnit::create([
            'id_item' => $item->id_item,
            'satuan_id' => $ml->id,
            'factor_to_base' => 1,
            'is_default' => true,
        ]);
        $service->replaceMaterials($first, $doctor, [[
            'id_item' => $item->id_item,
            'qty' => 2,
            'satuan_snapshot' => 'spoofed',
        ]]);
        $firstMaterial = $first->materials()->firstOrFail();
        $this->assertSame('Gauze', $firstMaterial->nama_item_snapshot);
        $this->assertSame('lembar', $firstMaterial->satuan_snapshot);
        $this->assertSame('2.000', (string) $firstMaterial->qty);
        $this->assertSame(1, $first->materials()->count());
        $this->assertSame(1, $second->materials()->count());

        $service->replaceMaterials($first, $doctor, []);
        $this->assertCount(0, $first->materials()->get());
        $this->assertCount(1, $second->materials()->get());
    }

    public function test_invalid_replacement_is_atomic_and_service_field_update_preserves_materials(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $item = $this->item('MAT-NEEDLE', 'Needle', 'lainnya');
        $service = app(RmeLayananMaterialService::class);
        $service->replaceMaterials($layanan, $doctor, [[
            'id_item' => $item->id_item,
            'qty' => 1,
            'satuan_snapshot' => 'pcs',
        ]]);

        try {
            $service->replaceMaterials($layanan, $doctor, [
                ['id_item' => $item->id_item, 'qty' => 2, 'satuan_snapshot' => 'pcs'],
                ['id_item' => 'UNKNOWN', 'qty' => 1, 'satuan_snapshot' => 'pcs'],
            ]);
            $this->fail('Expected invalid replacement to fail.');
        } catch (ValidationException) {
            $this->assertSame(1, $layanan->materials()->count());
            $this->assertSame('1.000', (string) $layanan->materials()->first()->qty);
        }

        $originalId = $layanan->id;
        app(RmeService::class)->updateDraft($layanan->rme, $doctor, ['keluhan' => 'Updated'], [[
            'id' => $layanan->id,
            'item_id' => $layanan->id_item,
            'jenis' => $layanan->jenis_layanan,
            'nama' => $layanan->nama_layanan,
            'qty' => $layanan->qty,
            'tarif' => $layanan->tarif,
            'kode_akun_pendapatan' => $layanan->kode_akun_pendapatan_snapshot,
            'catatan' => $layanan->catatan,
        ]]);

        $this->assertSame($originalId, $layanan->rme->layanan()->firstOrFail()->id);
        $this->assertSame(1, $layanan->materials()->count());

        // Omitting the layanan payload is different from explicitly replacing
        // one collection with an empty array.
        app(RmeService::class)->updateDraft($layanan->rme, $doctor, ['keluhan' => 'Without layanan payload']);
        $this->assertSame(1, $layanan->materials()->count());
    }

    public function test_draft_final_other_doctor_and_wrong_parent_mutations_are_rejected(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $other = $this->doctor('OTHER');
        $item = $this->item('MAT-COTTON', 'Cotton', 'lainnya');
        $service = app(RmeLayananMaterialService::class);

        foreach ([$other, $doctor] as $actor) {
            if ($actor === $doctor) {
                $layanan->rme()->update(['status_rme' => Rme::STATUS_DRAFT]);
            }
            try {
                $service->replaceMaterials($layanan, $actor, [[
                    'id_item' => $item->id_item,
                    'qty' => 1,
                    'satuan_snapshot' => 'pcs',
                ]]);
                $this->fail('Expected ownership/lifecycle rejection.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('materials', $exception->errors());
            }
        }

        $layanan->rme()->update(['status_rme' => Rme::STATUS_FINAL]);
        try {
            $service->replaceMaterials($layanan, $doctor, [[
                'id_item' => $item->id_item,
                'qty' => 1,
                'satuan_snapshot' => 'pcs',
            ]]);
            $this->fail('Expected final RME rejection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('materials', $exception->errors());
        }

        $foreign = RmeLayanan::create([
            'id_rme' => $layanan->id_rme,
            'jenis_layanan' => 'tindakan',
            'nama_layanan' => 'Other',
            'qty' => 1,
            'tarif' => 1,
        ]);
        $material = RmeLayananMaterial::create([
            'rme_layanan_id' => $foreign->id,
            'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item,
            'qty' => 1,
            'satuan_snapshot' => 'pcs',
            'urutan' => 1,
        ]);
        $this->assertNotSame($layanan->id, $material->rme_layanan_id);
    }

    public function test_item_deletion_nulls_identity_but_preserves_material_snapshots(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $item = $this->item('MAT-DELETE', 'Disposable Mask', 'lainnya', true, 'ml');
        app(RmeLayananMaterialService::class)->replaceMaterials($layanan, $doctor, [[
            'id_item' => $item->id_item,
            'qty' => '2.500',
            'satuan_snapshot' => 'mL',
        ]]);
        $material = $layanan->materials()->firstOrFail();

        $item->delete();
        $material->refresh();

        $this->assertNull($material->id_item);
        $this->assertSame('Disposable Mask', $material->nama_item_snapshot);
        $this->assertSame('ml', $material->satuan_snapshot);
        $this->assertSame('2.500', (string) $material->qty);
    }

    public function test_decimal_boundaries_are_preserved_and_invalid_values_rejected(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $item = $this->item('MAT-DECIMAL', 'Solution', 'lainnya', true, 'ml');
        $service = app(RmeLayananMaterialService::class);

        foreach (['1', '0.5', '0.25', '2.500', '0.001'] as $quantity) {
            $rows = $service->replaceMaterials($layanan, $doctor, [[
                'id_item' => $item->id_item,
                'qty' => $quantity,
                'satuan_snapshot' => 'mL',
            ]]);
            $this->assertSame(number_format((float) $quantity, 3, '.', ''), (string) $rows[0]->qty);
        }

        foreach (['0', '-1', '0.0001', '1000000000'] as $quantity) {
            try {
                $service->replaceMaterials($layanan, $doctor, [[
                    'id_item' => $item->id_item,
                    'qty' => $quantity,
                    'satuan_snapshot' => 'mL',
                ]]);
                $this->fail("Expected {$quantity} to be rejected.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('materials.0.qty', $exception->errors());
            }
        }
    }

    public function test_final_rme_freezes_materials_and_cancellation_rule_remains_intact(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $item = $this->item('MAT-FINAL', 'Needle', 'lainnya');
        $service = app(RmeLayananMaterialService::class);
        $service->replaceMaterials($layanan, $doctor, [[
            'id_item' => $item->id_item,
            'qty' => 1,
            'satuan_snapshot' => 'pcs',
        ]]);
        $layanan->rme()->update(['status_rme' => Rme::STATUS_FINAL]);
        $item->update(['nama_item' => 'Needle Updated']);

        $this->assertSame('Needle', $layanan->materials()->firstOrFail()->nama_item_snapshot);
        foreach (['replace', 'delete'] as $operation) {
            try {
                if ($operation === 'replace') {
                    $service->replaceMaterials($layanan, $doctor, []);
                } else {
                    $service->delete($layanan->materials()->firstOrFail(), $doctor);
                }
                $this->fail('Expected final lifecycle rejection.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('materials', $exception->errors());
            }
        }

        $layanan->rme()->update(['status_rme' => Rme::STATUS_CLAIMED]);
        $this->expectException(\RuntimeException::class);
        app(RmeService::class)->cancel($layanan->rme, $doctor->user);
    }

    public function test_deleting_service_cascades_materials_without_price_or_account_fields(): void
    {
        [$doctor, $layanan] = $this->fixture();
        $item = $this->item('MAT-MASK', 'Mask', 'lainnya');
        app(RmeLayananMaterialService::class)->replaceMaterials($layanan, $doctor, [[
            'id_item' => $item->id_item,
            'qty' => 1,
            'satuan_snapshot' => 'pcs',
        ]]);
        $materialId = $layanan->materials()->value('id');

        $layanan->delete();

        $this->assertDatabaseMissing('rme_layanan_materials', ['id' => $materialId]);
        $this->assertFalse(Schema::hasColumn('rme_layanan_materials', 'harga'));
        $this->assertFalse(Schema::hasColumn('rme_layanan_materials', 'subtotal'));
        $this->assertFalse(Schema::hasColumn('rme_layanan_materials', 'kode_akun_pendapatan'));
    }

    public function test_deleting_one_parent_cascades_only_its_materials(): void
    {
        [$doctor, $first] = $this->fixture('RME-PARENT-A');
        [, $second] = $this->fixture('RME-PARENT-B', $doctor);
        $firstItem = $this->item('MAT-PARENT-A', 'Mask A', 'lainnya');
        $secondItem = $this->item('MAT-PARENT-B', 'Mask B', 'lainnya');
        $service = app(RmeLayananMaterialService::class);

        $service->replaceMaterials($first, $doctor, [['id_item' => $firstItem->id_item, 'qty' => 1, 'satuan_snapshot' => 'pcs']]);
        $service->replaceMaterials($second, $doctor, [['id_item' => $secondItem->id_item, 'qty' => 1, 'satuan_snapshot' => 'pcs']]);
        $firstMaterialId = $first->materials()->value('id');
        $secondMaterialId = $second->materials()->value('id');

        $first->delete();

        $this->assertDatabaseMissing('rme_layanan_materials', ['id' => $firstMaterialId]);
        $this->assertDatabaseHas('rme_layanan_materials', ['id' => $secondMaterialId, 'rme_layanan_id' => $second->id]);
    }

    public function test_unassigned_rme_cannot_mutate_materials(): void
    {
        $doctor = $this->doctor('ASSIGNED');
        $patient = Pasien::create([
            'id_pasien' => 'PSN-ORPHAN',
            'no_rm' => 'RM-ORPHAN',
            'nama_pasien' => 'Orphan RME',
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
        $rme = Rme::create([
            'id_rme' => 'RME-ORPHAN',
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => null,
            'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => Rme::STATUS_CLAIMED,
        ]);
        $layanan = RmeLayanan::create([
            'id_rme' => $rme->id_rme,
            'jenis_layanan' => 'tindakan',
            'nama_layanan' => 'Orphan service',
            'qty' => 1,
            'tarif' => 1,
        ]);

        $this->expectException(ValidationException::class);
        app(RmeLayananMaterialService::class)->replaceMaterials($layanan, $doctor, []);
    }

    private function fixture(string $id = 'RME-MATERIAL', ?Dokter $doctor = null): array
    {
        $doctor ??= $this->doctor($id);
        $patient = Pasien::create([
            'id_pasien' => 'PSN-'.$id,
            'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Patient '.$id,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
        $rme = Rme::create([
            'id_rme' => $id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => Rme::STATUS_CLAIMED,
            'keluhan' => 'Keluhan',
        ]);
        DB::table('coas')->insertOrIgnore([
            'kode_akun' => '411',
            'nama_akun' => 'Penjualan Obat',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Item::firstOrCreate(
            ['id_item' => 'JSA001'],
            ['nama_item' => 'Consultation', 'tipe_item' => 'jasa', 'satuan' => 'unit', 'harga_default' => 1000, 'kode_akun_pendapatan' => '411', 'is_active' => true]
        );
        $layanan = RmeLayanan::create([
            'id_rme' => $rme->id_rme,
            'id_item' => 'JSA001',
            'jenis_layanan' => 'tindakan',
            'nama_layanan' => 'Consultation',
            'qty' => 1,
            'tarif' => 1000,
            'kode_akun_pendapatan_snapshot' => '411',
        ]);

        return [$doctor, $layanan];
    }

    private function doctor(string $suffix): Dokter
    {
        $user = \App\Models\User::factory()->create(['role' => 'dokter', 'status' => 'active']);

        return Dokter::create([
            'id_dokter' => 'DR-'.$suffix,
            'user_id' => $user->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function item(string $id, string $name, string $type, bool $active = true, string $unit = 'unit'): Item
    {
        DB::table('coas')->insertOrIgnore([
            'kode_akun' => '411',
            'nama_akun' => 'Penjualan Obat',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $item = Item::create([
            'id_item' => $id,
            'nama_item' => $name,
            'tipe_item' => $type,
            'satuan' => 'unit',
            'harga_default' => 1000,
            'kode_akun_pendapatan' => '411',
            'is_active' => $active,
        ]);

        $satuan = Satuan::firstOrCreate(['kode' => $unit], ['nama' => strtoupper($unit)]);
        ItemUnit::create([
            'id_item' => $item->id_item,
            'satuan_id' => $satuan->id,
            'factor_to_base' => 1,
            'is_default' => true,
        ]);

        return $item;
    }
}
