<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\RmeLayanan;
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
            ->assertSee('Bahan/Alat Habis Pakai')
            ->assertSee('Tambah Bahan')
            ->assertSee('Simpan Bahan')
            ->assertSee(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), false);
    }

    public function test_materials_are_saved_from_the_doctor_flow_with_server_snapshots(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture();
        $material = $this->item('MAT-UI', 'Masker Nebulizer', 'lainnya');

        $this->actingAs($doctor->user)
            ->put(route('dokter.ui.rme.layanan.materials.update', [$rme, $layanan]), [
                'material_item_id' => [$material->id_item],
                'material_qty' => ['0.5'],
                'material_unit' => ['pcs'],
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
            ->assertSee('Bahan/Alat Habis Pakai')
            ->assertSee('NaCl')
            ->assertSee('5')
            ->assertSee('mL')
            ->assertSee('Inhalasi')
            ->assertDontSee('Tambah Bahan')
            ->assertDontSee('Simpan Bahan')
            ->assertDontSee('NaCl Updated');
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

    private function item(string $id, string $name, string $type, bool $active = true): Item
    {
        DB::table('coas')->insertOrIgnore([
            'kode_akun' => '411',
            'nama_akun' => 'Penjualan Obat',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Item::firstOrCreate([
            'id_item' => $id,
        ], [
            'nama_item' => $name,
            'tipe_item' => $type,
            'satuan' => 'unit',
            'harga_default' => 1000,
            'kode_akun_pendapatan' => '411',
            'is_active' => $active,
        ]);
    }
}
