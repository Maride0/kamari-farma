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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RmeLayananMaterialDoctorUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_material_controls_for_a_persisted_service(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture();

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('id="planning-section"', false)
            ->assertSee('data-structured-services', false)
            ->assertSee('Bahan/Alat Habis Pakai')
            ->assertSee('Tambah Bahan')
            ->assertSee('Simpan Bahan')
            ->assertSee(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), false);
    }

    public function test_structured_services_are_rendered_once_inside_the_planning_section(): void
    {
        [$doctor, $rme] = $this->fixture('RME-UI-PLANNING');
        $rme->update(['tindakan' => 'Kontrol 3 hari dan observasi keluhan.']);

        $html = $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->getContent();

        $planningPosition = strpos($html, 'id="planning-section"');
        $servicesPosition = strpos($html, 'data-structured-services');

        $this->assertNotFalse($planningPosition);
        $this->assertNotFalse($servicesPosition);
        $this->assertGreaterThan($planningPosition, $servicesPosition);
        $this->assertSame(1, substr_count($html, 'Tindakan & Layanan Medis'));
        $this->assertStringContainsString('Rencana tindakan', $html);
        $this->assertStringContainsString('Kontrol 3 hari dan observasi keluhan.', $html);
    }

    public function test_materials_are_saved_from_the_doctor_flow_with_server_snapshots(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture();
        $material = $this->item('MAT-UI', 'Masker Nebulizer', 'lainnya', true, 'pcs');
        $material->update(['stok' => 20]);
        $detailCount = DB::table('detail_transaksis')->count();
        $journalCount = DB::table('jurnal_entries')->count();

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
                'material_item_id' => [$material->id_item],
                'material_qty' => ['0.5'],
                'material_unit' => ['spoofed'],
                'material_note' => ['sekali pakai'],
                'nama_item_snapshot' => ['Nama palsu'],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('rme_layanan_materials', [
            'rme_layanan_id' => $layanan->id,
            'id_item' => $material->id_item,
            'nama_item_snapshot' => 'Masker Nebulizer',
            'qty' => '0.500',
            'satuan_snapshot' => 'pcs',
        ]);
        $this->assertSame(20, (int) $material->fresh()->stok);
        $this->assertSame($detailCount, DB::table('detail_transaksis')->count());
        $this->assertSame($journalCount, DB::table('jurnal_entries')->count());
    }

    public function test_material_save_supports_json_without_redirecting_or_replacing_the_rme_form(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-ASYNC');
        $material = $this->item('MAT-ASYNC', 'Kasa Async', 'lainnya', true, 'pcs');

        $this->actingAs($doctor->user)
            ->putJson(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
                'material_item_id' => [$material->id_item],
                'material_qty' => ['1.5'],
                'material_note' => ['Tetap di halaman'],
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Bahan/alat habis pakai layanan diperbarui.',
            ]);

        $this->assertDatabaseHas('rme_layanan_materials', [
            'rme_layanan_id' => $layanan->id,
            'id_item' => $material->id_item,
            'qty' => '1.500',
        ]);

        $html = $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('data-material-save', $html);
        $this->assertStringContainsString('data-material-feedback', $html);
        $this->assertStringContainsString("fetch(form.action", $html);
        $this->assertStringNotContainsString('location.reload', $html);
    }

    public function test_invalid_json_material_save_returns_controlled_validation_without_redirect(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-ASYNC-INVALID');
        $invalid = $this->item('MAT-ASYNC-JASA', 'Bukan Bahan', 'jasa');

        $this->actingAs($doctor->user)
            ->putJson(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
                'material_item_id' => [$invalid->id_item],
                'material_qty' => ['1'],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors']);

        $this->assertSame(0, $layanan->materials()->count());
    }

    public function test_each_material_editor_targets_its_own_service_form(): void
    {
        [$doctor, $rme, $first] = $this->fixture('RME-UI-ASYNC-MULTI');
        $second = RmeLayanan::create([
            'id_rme' => $rme->id_rme,
            'id_item' => 'JSA001',
            'jenis_layanan' => 'tindakan',
            'nama_layanan' => 'Layanan Kedua',
            'qty' => 1,
            'tarif' => 1000,
        ]);

        $html = $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->getContent();

        foreach ([$first, $second] as $service) {
            $this->assertStringContainsString('id="material-form-'.$service->id.'"', $html);
            $this->assertStringContainsString('data-material-form-id="material-form-'.$service->id.'"', $html);
            $this->assertStringContainsString('form="material-form-'.$service->id.'"', $html);
            $this->assertStringContainsString(route('dokter.ui.rme.layanan.materials.update', [$rme, $service]), $html);
        }
    }

    public function test_material_selector_returns_master_unit_and_ui_does_not_offer_editable_unit_input(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-UNIT');
        $material = $this->item('MAT-UNIT', 'Masker Unit', 'lainnya', true, 'pcs');

        $this->actingAs($doctor->user)
            ->getJson(route('dokter.ui.items.materials'))
            ->assertOk()
            ->assertJsonFragment(['id_item' => $material->id_item, 'nama_item' => $material->nama_item, 'satuan' => 'pcs']);

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('data-material-unit', false)
            ->assertDontSee('name="material_unit[]"', false);
    }

    public function test_item_without_master_unit_is_rejected_cleanly(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-NO-UNIT');
        $material = $this->itemWithoutUnit('MAT-NO-UNIT', 'No Unit', 'lainnya');

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
                'material_item_id' => [$material->id_item],
                'material_qty' => ['1'],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('materials.0.id_item');
    }

    public function test_material_quantity_inputs_use_human_decimal_format_without_rounding(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-QTY-FORMAT');
        foreach ([
            ['MAT-QTY-ONE', 'Masker Satu', '1.000'],
            ['MAT-QTY-HALF', 'Masker Setengah', '0.500'],
            ['MAT-QTY-FRACTION', 'Cairan', '0.125'],
        ] as [$id, $name, $qty]) {
            $item = $this->item($id, $name, 'lainnya', true, 'pcs');
            RmeLayananMaterial::create([
                'rme_layanan_id' => $layanan->id,
                'id_item' => $item->id_item,
                'nama_item_snapshot' => $name,
                'qty' => $qty,
                'satuan_snapshot' => 'pcs',
                'urutan' => RmeLayananMaterial::where('rme_layanan_id', $layanan->id)->count() + 1,
            ]);
        }

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('value="1"', false)
            ->assertSee('value="0.5"', false)
            ->assertSee('value="0.125"', false)
            ->assertDontSee('value="1.000"', false)
            ->assertDontSee('value="0.500"', false);
    }

    public function test_doctor_service_and_material_presentation_hides_pricing(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-CLINICAL-ONLY');
        $material = $this->item('MAT-PRICE-HIDDEN', 'Masker Harga', 'lainnya', true, 'pcs');
        $material->update(['harga_default' => 9999]);
        RmeLayananMaterial::create([
            'rme_layanan_id' => $layanan->id,
            'id_item' => $material->id_item,
            'nama_item_snapshot' => 'Masker Harga',
            'qty' => '1.000',
            'satuan_snapshot' => 'pcs',
            'catatan' => 'Sekali pakai',
            'urutan' => 1,
        ]);

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('data-current-nama="Konsultasi Dokter"', false)
            ->assertSee('1')
            ->assertSee('Keluhan')
            ->assertSee('Masker Harga')
            ->assertDontSee('1.000')
            ->assertSee('pcs')
            ->assertSee('Sekali pakai')
            ->assertDontSee('Rp 9.999')
            ->assertDontSee('Tarif')
            ->assertDontSee('Subtotal')
            ->assertDontSee('Total Jasa')
            ->assertDontSee('Harga Material')
            ->assertDontSee('Subtotal Material')
            ->assertDontSee('Total Material');
    }

    public function test_material_search_returns_only_active_lainnya_items(): void
    {
        [$doctor] = $this->fixture();
        $lainnya = $this->item('MAT-SEARCH-OTHER', 'Kasa Steril', 'lainnya');
        $this->item('MAT-SEARCH-OBAT', 'Amoxicillin', 'obat');
        $this->item('MAT-SEARCH-JASA', 'Jasa Salah', 'jasa');
        $this->item('MAT-SEARCH-INACTIVE', 'Kasa Lama', 'lainnya', false);

        $response = $this->actingAs($doctor->user)
            ->getJson(route('dokter.ui.items.materials'))
            ->assertOk();

        $this->assertSame([$lainnya->id_item], collect($response->json())->pluck('id_item')->all());
    }

    public function test_active_obat_is_rejected_by_doctor_material_flow(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-OBAT-REJECT');
        $obat = $this->item('MAT-UI-OBAT', 'Domperidone', 'obat');

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
                'material_item_id' => [$obat->id_item],
                'material_qty' => ['1'],
                'material_unit' => ['tablet'],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('materials.0.id_item');
    }

    public function test_invalid_material_submission_keeps_existing_rows_and_normal_rme_save_does_not_clear_them(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture();
        $valid = $this->item('MAT-VALID', 'Kasa', 'lainnya');
        $invalid = $this->item('MAT-SERVICE', 'Jasa Salah', 'jasa');

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
            'material_item_id' => [$valid->id_item],
            'material_qty' => ['1'],
            'material_unit' => ['lembar'],
        ]);

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
                'material_item_id' => [$valid->id_item, $invalid->id_item],
                'material_qty' => ['2', '1'],
                'material_unit' => ['lembar', 'unit'],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('materials.1.id_item');

        $this->assertSame(1, $layanan->materials()->count());
        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.update', $rme), ['keluhan' => 'Keluhan diperbarui'])
            ->assertRedirect();
        $this->assertSame(1, $layanan->materials()->count());
    }

    public function test_multiple_services_are_isolated_and_explicit_clear_affects_only_one(): void
    {
        [$doctor, $rme, $first] = $this->fixture('RME-UI-ISOLATION');
        $second = RmeLayanan::create([
            'id_rme' => $rme->id_rme,
            'id_item' => 'JSA001',
            'jenis_layanan' => 'tindakan',
            'nama_layanan' => 'Second service',
            'qty' => 1,
            'tarif' => 1000,
        ]);
        $firstMaterial = $this->item('MAT-FIRST', 'Mask A', 'lainnya');
        $secondMaterial = $this->item('MAT-SECOND', 'Mask B', 'lainnya');

        foreach ([[$first, $firstMaterial], [$second, $secondMaterial]] as [$service, $item]) {
            $this->actingAs($doctor->user)->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $service]), [
                'material_item_id' => [$item->id_item],
                'material_qty' => ['1'],
                'material_unit' => ['pcs'],
            ]);
        }

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $first]), [])
            ->assertRedirect();
        $this->assertSame(0, $first->materials()->count());
        $this->assertSame(1, $second->materials()->count());
    }

    public function test_cross_parent_other_doctor_and_final_rme_mutations_are_rejected(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-A');
        [, $otherRme, $otherService] = $this->fixture('RME-UI-B');
        $material = $this->item('MAT-SECURITY', 'Gauze', 'lainnya');

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$otherRme, $layanan]), [
                'material_item_id' => [$material->id_item],
                'material_qty' => ['1'],
                'material_unit' => ['pcs'],
            ])
            ->assertNotFound();

        $otherDoctor = $this->doctor('UI-OTHER');
        $this->actingAs($otherDoctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [])
            ->assertRedirect()
            ->assertSessionHasErrors('materials');

        $rme->update(['status_rme' => Rme::STATUS_FINAL]);
        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [])
            ->assertRedirect()
            ->assertSessionHasErrors('materials');

        $this->assertSame(0, $otherService->materials()->count());
    }

    public function test_final_rme_presents_snapshots_without_material_controls(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-FINAL');
        $material = $this->item('MAT-FINAL-UI', 'NaCl', 'obat');
        $material->update(['harga_default' => 9999]);
        \App\Models\RmeLayananMaterial::create([
            'rme_layanan_id' => $layanan->id,
            'id_item' => $material->id_item,
            'nama_item_snapshot' => 'NaCl',
            'qty' => '5',
            'satuan_snapshot' => 'mL',
            'catatan' => 'Inhalasi',
            'urutan' => 1,
        ]);
        $rme->update(['status_rme' => Rme::STATUS_FINAL]);
        $material->update(['nama_item' => 'NaCl Updated']);

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('id="planning-section"', false)
            ->assertSee('data-structured-services', false)
            ->assertSee('Bahan/Alat Habis Pakai')
            ->assertSee('NaCl')
            ->assertSee('5')
            ->assertSee('mL')
            ->assertSee('Inhalasi')
            ->assertDontSee('Rp 9.999')
            ->assertDontSee('Tarif')
            ->assertDontSee('Subtotal')
            ->assertDontSee('Total Jasa')
            ->assertDontSee('Tambah Bahan')
            ->assertDontSee('Simpan Bahan')
            ->assertDontSee('NaCl Updated');
    }

    public function test_unsaved_service_exposes_material_capability_without_creating_material_forms(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UNSAVED-MATERIAL');
        $layanan->delete();
        $html = $this->actingAs($doctor->user)->withSession(['_old_input' => [
            'layanan_id' => [''], 'layanan_jenis' => ['tindakan'], 'layanan_item_id' => ['JSA001'],
            'layanan_nama' => ['Konsultasi Dokter'], 'layanan_qty' => [1], 'layanan_tarif' => [1000], 'layanan_catatan' => [''],
        ]])->get(route('dokter.ui.rme.show', $rme))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[@id="layananRows"]//tr[@data-unsaved-service-materials]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-material-editor]')->length);
        $this->assertStringContainsString('Bahan/Alat Habis Pakai', $html);
        $this->assertStringContainsString('Simpan rekam medis terlebih dahulu untuk mencatat bahan/alat.', $html);
        $this->assertStringContainsString('id="unsaved-material-row-template"', $html);
        $this->assertDatabaseCount('rme_layanans', 0);
        $this->assertDatabaseCount('rme_layanan_materials', 0);
    }

    public function test_persisted_editor_wires_explicit_save_and_finalization_safety_without_mutating_get(): void
    {
        [$doctor, $rme] = $this->fixture('RME-MATERIAL-SAFETY');
        $before = $rme->refresh()->getAttributes();
        $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $rme))->assertOk()
            ->assertSee('data-material-editor', false)->assertSee('Simpan Bahan')->assertSee('Simpan Rekam Medis')
            ->assertSee('Finalisasi RME')->assertSee('Perubahan bagian ini disimpan melalui Simpan Bahan.')
            ->assertSee('/js/rme-material-safety.js', false)->assertSee('id="material-finalization-feedback"', false)
            ->assertSee('guardFinalization(event,', false)->assertSee('materialState.beginSave()', false);
        $this->assertSame($before, $rme->refresh()->getAttributes());
        $this->assertDatabaseCount('rme_layanan_materials', 0);
    }

    private function fixture(string $id = 'RME-UI'): array
    {
        $doctor = $this->doctor($id);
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
        $this->item('JSA001', 'Konsultasi Dokter', 'jasa');
        $layanan = RmeLayanan::create([
            'id_rme' => $rme->id_rme,
            'id_item' => 'JSA001',
            'jenis_layanan' => 'tindakan',
            'nama_layanan' => 'Konsultasi Dokter',
            'qty' => 1,
            'tarif' => 1000,
        ]);

        return [$doctor, $rme, $layanan];
    }

    private function doctor(string $suffix): Dokter
    {
        $user = \App\Models\User::factory()->create(['role' => 'dokter', 'status' => 'active']);

        return Dokter::create(['id_dokter' => 'DR-'.$suffix, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function item(string $id, string $name, string $type, bool $active = true, string $unit = 'unit'): Item
    {
        DB::table('coas')->insertOrIgnore([
            'kode_akun' => '411',
            'nama_akun' => 'Penjualan Obat',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $item = Item::firstOrCreate([
            'id_item' => $id,
        ], [
            'nama_item' => $name,
            'tipe_item' => $type,
            'satuan' => 'unit',
            'harga_default' => 1000,
            'kode_akun_pendapatan' => '411',
            'is_active' => $active,
        ]);

        $satuan = Satuan::firstOrCreate(['kode' => $unit], ['nama' => strtoupper($unit)]);
        ItemUnit::firstOrCreate([
            'id_item' => $item->id_item,
            'satuan_id' => $satuan->id,
        ], [
            'factor_to_base' => 1,
            'is_default' => true,
        ]);

        return $item;
    }

    private function itemWithoutUnit(string $id, string $name, string $type): Item
    {
        DB::table('coas')->insertOrIgnore([
            'kode_akun' => '411',
            'nama_akun' => 'Penjualan Obat',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Item::create([
            'id_item' => $id,
            'nama_item' => $name,
            'tipe_item' => $type,
            'satuan' => null,
            'harga_default' => 1000,
            'kode_akun_pendapatan' => '411',
            'is_active' => true,
        ]);
    }
}
