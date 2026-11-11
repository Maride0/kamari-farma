<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\RmeLayananMaterial;
use App\Models\Satuan;
use App\Services\RmeLayananMaterialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class RmeLayananMaterialDoctorUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_numeric_redisplay_preserves_integer_zeros_and_service_controls_use_integer_steps(): void
    {
        [$doctor, $rme] = $this->fixture('RME-NUMERIC-REDISPLAY');
        foreach ([['30', '80', '30', '80'], ['36.50', '1.000', '36.5', '1']] as [$head, $waist, $expectedHead, $expectedWaist]) {
            $html = $this->actingAs($doctor->user)
                ->withSession(['_old_input' => ['lingkar_kepala' => $head, 'lingkar_perut' => $waist]])
                ->get(route('dokter.ui.rme.show', $rme))->assertOk()->getContent();
            foreach (['lingkar_kepala' => $expectedHead, 'lingkar_perut' => $expectedWaist] as $field => $value) {
                $this->assertMatchesRegularExpression('/name="'.$field.'"[^>]*value="'.preg_quote($value, '/').'"/s', $html);
            }
            $this->assertStringContainsString('name="layanan_qty[]" min="1" step="1"', $html);
            $this->assertStringNotContainsString('name="layanan_qty[]" min="1" step="0.001"', $html);
            $this->assertStringContainsString('data-numeric-wheel-guard id="rme-draft-form"', $html);
        }
    }

    public function test_owner_sees_material_controls_for_a_persisted_service(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture();

        $html = $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('id="planning-section"', false)
            ->assertSee('data-structured-services', false)
            ->assertSee('Bahan/Alat Habis Pakai')
            ->assertSee('Tambah Bahan')
            ->assertSee('Bahan akan disimpan bersama layanan saat RME disimpan.')
            ->assertSee('data-material-key="existing_'.$layanan->id.'"', false)
            ->assertDontSee('Simpan Bahan');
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
        $material = $this->item('MAT-UI', 'Cairan Perawatan', 'lainnya', true, 'ml');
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
            'nama_item_snapshot' => 'Cairan Perawatan',
            'qty' => '0.500',
            'satuan_snapshot' => 'ml',
        ]);
        $this->assertSame(20, (int) $material->fresh()->stok);
        $this->assertSame($detailCount, DB::table('detail_transaksis')->count());
        $this->assertSame($journalCount, DB::table('jurnal_entries')->count());
    }

    public function test_discrete_material_units_persist_whole_quantities_and_measured_units_keep_decimals(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-DISCRETE-VALID');
        $pcsOne = $this->item('MAT-PCS-ONE', 'Masker satu', 'lainnya', true, 'pcs');
        $pcsTwo = $this->item('MAT-PCS-TWO', 'Masker dua', 'lainnya', true, 'pcs');
        $tablet = $this->item('MAT-TABLET-ONE', 'Tablet demo', 'lainnya', true, 'tablet');
        $ml = $this->item('MAT-ML-DECIMAL', 'Cairan demo', 'lainnya', true, 'ml');

        app(RmeLayananMaterialService::class)->replaceMaterials($layanan, $doctor, [
            ['id_item' => $pcsOne->id_item, 'qty' => '1'],
            ['id_item' => $pcsTwo->id_item, 'qty' => '2'],
            ['id_item' => $tablet->id_item, 'qty' => '1'],
            ['id_item' => $ml->id_item, 'qty' => '0.375'],
        ]);

        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $pcsOne->id_item, 'qty' => '1.000']);
        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $pcsTwo->id_item, 'qty' => '2.000']);
        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $tablet->id_item, 'qty' => '1.000']);
        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $ml->id_item, 'qty' => '0.375']);
    }

    public function test_fractional_pcs_quantity_is_rejected_with_unit_specific_message(): void
    {
        [$doctor, , $layanan] = $this->fixture('RME-DISCRETE-PCS-983');
        $pcs = $this->item('MAT-PCS-983', 'Masker fraksi', 'lainnya', true, 'pcs');

        try {
            app(RmeLayananMaterialService::class)->replaceMaterials($layanan, $doctor, [
                ['id_item' => $pcs->id_item, 'qty' => '0.983'],
            ]);
            $this->fail('Fractional PCS quantity should be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame(
                'Jumlah bahan dengan satuan PCS harus berupa bilangan bulat.',
                $exception->errors()['materials.0.qty'][0]
            );
        }

        $this->assertDatabaseCount('rme_layanan_materials', 0);
    }

    public function test_fractional_pcs_and_tablet_quantities_are_rejected(): void
    {
        [$doctor, , $layanan] = $this->fixture('RME-DISCRETE-FRACTIONS');
        $pcs = $this->item('MAT-PCS-15', 'Masker setengah', 'lainnya', true, 'pcs');
        $tablet = $this->item('MAT-TABLET-HALF', 'Tablet setengah', 'lainnya', true, 'tablet');

        foreach ([[$pcs, '1.5', 'PCS'], [$tablet, '0.5', 'TABLET']] as [$item, $quantity, $unit]) {
            try {
                app(RmeLayananMaterialService::class)->replaceMaterials($layanan, $doctor, [
                    ['id_item' => $item->id_item, 'qty' => $quantity],
                ]);
                $this->fail("Fractional {$unit} quantity should be rejected.");
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertSame(
                    "Jumlah bahan dengan satuan {$unit} harus berupa bilangan bulat.",
                    $exception->errors()['materials.0.qty'][0]
                );
            }
        }

        $this->assertDatabaseCount('rme_layanan_materials', 0);
    }

    public function test_sparse_nested_material_rows_keep_each_item_paired_with_its_quantity(): void
    {
        [$doctor, $rme] = $this->fixture('RME-MATERIAL-SPARSE-KEYS');
        $this->item('JSA002', 'TINDAKAN: NEBULIZER', 'jasa');
        $this->item('JSA003', 'TINDAKAN: RAWAT LUKA', 'jasa');
        $pcs = $this->item('MAT-SPARSE-PCS', 'Masker sparse', 'lainnya', true, 'pcs');
        $ml = $this->item('MAT-SPARSE-ML', 'Cairan sparse', 'lainnya', true, 'ml');
        $tablet = $this->item('MAT-SPARSE-TABLET', 'Tablet sparse', 'lainnya', true, 'tablet');

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), [
            'keluhan' => 'Keluhan',
            'layanan_id' => ['', ''],
            'layanan_key' => ['tmp_sparse_a', 'tmp_sparse_b'],
            'layanan_jenis' => ['tindakan', 'tindakan'],
            'layanan_item_id' => ['JSA002', 'JSA003'],
            'layanan_qty' => [1, 1],
            'layanan_catatan' => ['', ''],
            'layanan_material_group_keys' => ['tmp_sparse_a', 'tmp_sparse_b'],
            'layanan_materials' => [
                'tmp_sparse_a' => [
                    2 => ['id_item' => $pcs->id_item, 'qty' => '2', 'catatan' => 'retained after row removal'],
                    5 => ['id_item' => $ml->id_item, 'qty' => '0.375', 'catatan' => 'later row'],
                ],
                'tmp_sparse_b' => [4 => ['id_item' => $tablet->id_item, 'qty' => '1', 'catatan' => 'separate service']],
            ],
        ])->assertRedirect()->assertSessionHas('success');

        $first = $rme->layanan()->where('id_item', 'JSA002')->with('materials')->sole();
        $this->assertSame([
            [$ml->id_item, '0.375'],
            [$pcs->id_item, '2.000'],
        ], $first->materials->sortBy('id_item')->map(fn ($row) => [$row->id_item, $row->qty])->values()->all());

        $second = $rme->layanan()->where('id_item', 'JSA003')->with('materials')->sole();
        $this->assertSame([[$tablet->id_item, '1.000']], $second->materials->map(fn ($row) => [$row->id_item, $row->qty])->all());
    }

    public function test_rme_update_traces_raw_normalized_and_persisted_material_quantities(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-MATERIAL-QUANTITY-TRACE');
        $kit = $this->item('ITM-TRACE-KIT', 'Nebulizer Kit / Cup', 'lainnya', true, 'pcs');
        $masker = $this->item('ITM-TRACE-MASKER', 'Masker Nebulizer Dewasa', 'lainnya', true, 'pcs');
        Log::spy();

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), [
            'keluhan' => 'Keluhan',
            'layanan_id' => [$layanan->id],
            'layanan_key' => ['existing_'.$layanan->id],
            'layanan_jenis' => ['tindakan'],
            'layanan_item_id' => ['JSA001'],
            'layanan_qty' => [1],
            'layanan_catatan' => [''],
            'layanan_material_group_keys' => ['existing_'.$layanan->id],
            'layanan_materials' => ['existing_'.$layanan->id => [
                ['id_item' => $kit->id_item, 'qty' => '1', 'catatan' => 'kit'],
                ['id_item' => $masker->id_item, 'qty' => '2', 'catatan' => 'masker'],
            ]],
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $kit->id_item, 'qty' => '1.000']);
        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $masker->id_item, 'qty' => '2.000']);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('debug')->with(
            'RME material quantity trace: raw_request',
            \Mockery::on(fn ($context) => $context['rme_id'] === $rme->id_rme
                && $context['service_form_key'] === 'existing_'.$layanan->id
                && $context['material_item_id'] === $kit->id_item
                && $context['raw_qty'] === '1'
                && $context['normalized_qty'] === null)
        )->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('debug')->with(
            'RME material quantity trace: normalized',
            \Mockery::on(fn ($context) => $context['material_item_id'] === $kit->id_item
                && $context['raw_qty'] === '1'
                && $context['normalized_qty'] === '1.000'
                && $context['unit_code'] === 'pcs')
        )->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('debug')->with(
            'RME material quantity trace: persisted',
            \Mockery::on(fn ($context) => $context['material_item_id'] === $kit->id_item
                && $context['raw_qty'] === '1'
                && $context['normalized_qty'] === '1.000'
                && $context['unit_code'] === 'pcs')
        )->once();

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), [
            'keluhan' => 'Keluhan',
            'layanan_id' => [$layanan->id],
            'layanan_key' => ['existing_'.$layanan->id],
            'layanan_jenis' => ['tindakan'],
            'layanan_item_id' => ['JSA001'],
            'layanan_qty' => [1],
            'layanan_catatan' => [''],
            'layanan_material_group_keys' => ['existing_'.$layanan->id],
            'layanan_materials' => ['existing_'.$layanan->id => [
                ['id_item' => $kit->id_item, 'qty' => '0.983', 'catatan' => 'invalid'],
            ]],
        ])->assertSessionHasErrors();

        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $kit->id_item, 'qty' => '1.000']);
        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $masker->id_item, 'qty' => '2.000']);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('debug')->with(
            'RME material quantity trace: rejected_discrete_fraction',
            \Mockery::on(fn ($context) => $context['material_item_id'] === $kit->id_item
                && $context['raw_qty'] === '0.983'
                && $context['normalized_qty'] === '0.983'
                && $context['unit_code'] === 'pcs')
        )->once();
    }

    public function test_multiple_material_quantities_remain_attached_to_item_ids_after_removal_and_resave(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-MATERIAL-REMOVE-RESAVE');
        $masker = $this->item('ITM-RESAVE-MASKER', 'Masker Nebulizer Dewasa', 'lainnya', true, 'pcs');
        $kit = $this->item('ITM-RESAVE-KIT', 'Nebulizer Kit / Cup', 'lainnya', true, 'pcs');
        $spuit = $this->item('ITM-RESAVE-SPUIT', 'Spuit 3 mL', 'lainnya', true, 'pcs');

        $payload = [
            'keluhan' => 'Keluhan', 'layanan_id' => [$layanan->id], 'layanan_key' => ['existing_'.$layanan->id],
            'layanan_jenis' => ['tindakan'], 'layanan_item_id' => ['JSA001'], 'layanan_qty' => [1], 'layanan_catatan' => [''],
            'layanan_material_group_keys' => ['existing_'.$layanan->id],
        ];
        $payload['layanan_materials'] = ['existing_'.$layanan->id => [
            0 => ['id_item' => $masker->id_item, 'qty' => '1', 'catatan' => 'masker'],
            1 => ['id_item' => $kit->id_item, 'qty' => '1', 'catatan' => 'kit'],
        ]];
        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), $payload)->assertRedirect()->assertSessionHas('success');

        $payload['layanan_materials'] = ['existing_'.$layanan->id => [
            0 => ['id_item' => $masker->id_item, 'qty' => '1', 'catatan' => 'masker'],
            2 => ['id_item' => $spuit->id_item, 'qty' => '2', 'catatan' => 'new after removal'],
        ]];
        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), $payload)->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $masker->id_item, 'qty' => '1.000']);
        $this->assertDatabaseHas('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $spuit->id_item, 'qty' => '2.000']);
        $this->assertDatabaseMissing('rme_layanan_materials', ['rme_layanan_id' => $layanan->id, 'id_item' => $kit->id_item]);
    }

    public function test_material_quantity_step_tracks_discrete_and_measured_units(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-MATERIAL-QTY-STEP');
        $pcs = $this->item('MAT-STEP-PCS', 'Masker step', 'lainnya', true, 'pcs');
        RmeLayananMaterial::create([
            'rme_layanan_id' => $layanan->id,
            'id_item' => $pcs->id_item,
            'nama_item_snapshot' => $pcs->nama_item,
            'qty' => '1.000',
            'satuan_snapshot' => 'pcs',
            'urutan' => 1,
        ]);

        $html = $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $rme))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="layanan_materials\[[^]]+\]\[0\]\[qty\]"[^>]*min="1"[^>]*step="1"/', $html);
        $this->assertStringContainsString("quantity.step = discrete ? '1' : '0.001';", $html);
        $this->assertStringContainsString("quantity.min = discrete ? '1' : '0.001';", $html);
        $this->assertStringContainsString('window.KamariRmeMaterialUi.updateUnit(select)', $html);
    }

    public function test_material_save_supports_json_without_redirecting_or_replacing_the_rme_form(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-ASYNC');
        $material = $this->item('MAT-ASYNC', 'Cairan Async', 'lainnya', true, 'ml');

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
        $this->assertStringContainsString('data-material-add', $html);
        $this->assertStringNotContainsString('data-material-save', $html);
        $this->assertStringNotContainsString('fetch(form.action', $html);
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
            $this->assertStringContainsString('data-material-key="existing_'.$service->id.'"', $html);
            $this->assertStringContainsString('value="existing_'.$service->id.'"', $html);
        }
        $this->assertStringNotContainsString('id="material-form-', $html);
        $this->assertStringNotContainsString('data-material-save', $html);
    }

    public function test_material_selector_returns_master_unit_and_ui_does_not_offer_editable_unit_input(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-UNIT');
        $material = $this->item('MAT-UNIT', 'Masker Unit', 'lainnya', true, 'pcs');

        $this->actingAs($doctor->user)
            ->getJson(route('dokter.ui.items.materials'))
            ->assertOk()
            ->assertJsonFragment(['id_item' => $material->id_item, 'nama_item' => $material->nama_item, 'satuan' => 'pcs']);

        $html = $this->actingAs($doctor->user)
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
            ['MAT-QTY-HALF', 'Cairan Setengah', '0.500'],
            ['MAT-QTY-FRACTION', 'Cairan', '0.125'],
        ] as [$id, $name, $qty]) {
            $item = $this->item($id, $name, 'lainnya', true, 'ml');
            RmeLayananMaterial::create([
                'rme_layanan_id' => $layanan->id,
                'id_item' => $item->id_item,
                'nama_item_snapshot' => $name,
                'qty' => $qty,
                'satuan_snapshot' => 'ml',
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
        $this->item('JSA-MAT-SEARCH', 'Item Awalan JSA', 'lainnya');

        $response = $this->actingAs($doctor->user)
            ->getJson(route('dokter.ui.items.materials'))
            ->assertOk();

        $this->assertSame([$lainnya->id_item], collect($response->json())->pluck('id_item')->all());
    }

    public function test_material_options_and_remove_controls_are_available_only_for_selected_services(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-UI-MATERIAL-GATE');

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $rme))
            ->assertOk()
            ->assertSee('data-material-controls', false)
            ->assertSee('data-material-key="existing_'.$layanan->id.'"', false)
            ->assertSee('data-material-group-key', false);

        $view = file_get_contents(resource_path('views/dokter/ui/rme_show.blade.php'));
        $this->assertStringContainsString('if (!serviceSelect || !serviceSelect.value) return;', $view);
        $this->assertStringContainsString("rows.addEventListener('click'", $view);
        $this->assertStringContainsString('window.KamariRmeMaterialUi.loadItems(select)', $view);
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

        $html = $this->actingAs($doctor->user)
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
            ->assertDontSee('NaCl Updated')
            ->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//*[@id="layananRows"]//button[@data-material-add]')->length);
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
        $this->assertGreaterThanOrEqual(1, $xpath->query('//*[@id="layananRows"]//tr[@data-service-materials]')->length);
        $this->assertSame($xpath->query('//*[@id="layananRows"]//tr[@data-service-materials]')->length,
            $xpath->query('//*[@id="layananRows"]//div[@data-material-editor]')->length);
        $this->assertStringContainsString('Bahan/Alat Habis Pakai', $html);
        $this->assertStringContainsString('data-material-add', $html);
        $this->assertStringNotContainsString('Simpan rekam medis terlebih dahulu', $html);
        $this->assertStringNotContainsString('id="unsaved-material-row-template"', $html);
        $this->assertDatabaseCount('rme_layanans', 0);
        $this->assertDatabaseCount('rme_layanan_materials', 0);
    }

    public function test_persisted_material_editor_is_part_of_rme_save_without_mutating_get(): void
    {
        [$doctor, $rme] = $this->fixture('RME-MATERIAL-SAFETY');
        $before = $rme->refresh()->getAttributes();
        $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $rme))->assertOk()
            ->assertSee('data-material-editor', false)->assertSee('Simpan Rekam Medis')
            ->assertSee('Finalisasi RME')->assertSee('Bahan akan disimpan bersama layanan saat RME disimpan.')
            ->assertSee('data-material-key="existing_'.$rme->layanan()->first()->id.'"', false)
            ->assertDontSee('Simpan Bahan');
        $this->assertSame($before, $rme->refresh()->getAttributes());
        $this->assertDatabaseCount('rme_layanan_materials', 0);
    }

    public function test_new_service_and_its_materials_are_saved_atomically_in_one_rme_update(): void
    {
        [$doctor, $rme] = $this->fixture('RME-SAME-SAVE');
        $this->item('JSA002', 'TINDAKAN: NEBULIZER', 'jasa');
        $this->item('JSA003', 'TINDAKAN: RAWAT LUKA', 'jasa');
        $masker = $this->item('MAT-SAME-MASKER', 'Masker Nebulizer', 'lainnya', true, 'pcs');
        $spuit = $this->item('MAT-SAME-SPUIT', 'Spuit 3 mL', 'lainnya', true, 'pcs');
        $kasa = $this->item('MAT-SAME-KASA', 'Kasa Steril', 'lainnya', true, 'pcs');

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), [
            'keluhan' => 'Keluhan',
            'layanan_id' => ['', ''],
            'layanan_key' => ['tmp_nebulizer', 'tmp_wound'],
            'layanan_jenis' => ['tindakan', 'tindakan'],
            'layanan_item_id' => ['JSA002', 'JSA003'],
            'layanan_qty' => [1, 1],
            'layanan_catatan' => ['', ''],
            'layanan_material_group_keys' => ['tmp_nebulizer', 'tmp_wound'],
            'layanan_materials' => ['tmp_nebulizer' => [
                ['id_item' => $masker->id_item, 'qty' => '1', 'catatan' => 'masker'],
                ['id_item' => $spuit->id_item, 'qty' => '2', 'catatan' => 'spuit'],
            ], 'tmp_wound' => [
                ['id_item' => $kasa->id_item, 'qty' => '3', 'catatan' => 'kasa'],
            ]],
        ])->assertRedirect()->assertSessionHas('success');

        $service = $rme->layanan()->where('id_item', 'JSA002')->with('materials')->sole();
        $this->assertEqualsCanonicalizing([$masker->id_item, $spuit->id_item], $service->materials->pluck('id_item')->all());
        $this->assertSame(2, $service->materials->count());
        $wound = $rme->layanan()->where('id_item', 'JSA003')->with('materials')->sole();
        $this->assertSame([$kasa->id_item], $wound->materials->pluck('id_item')->all());
    }

    public function test_existing_service_materials_can_be_changed_in_the_same_rme_save(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-EXISTING-SAME-SAVE');
        $material = $this->item('MAT-EXISTING-SAME-SAVE', 'Cairan Perawatan', 'lainnya', true, 'ml');

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), [
            'keluhan' => 'Keluhan', 'layanan_id' => [$layanan->id], 'layanan_key' => ['existing_'.$layanan->id],
            'layanan_jenis' => ['tindakan'], 'layanan_item_id' => ['JSA001'], 'layanan_qty' => [1],
            'layanan_catatan' => [''], 'layanan_material_group_keys' => ['existing_'.$layanan->id],
            'layanan_materials' => ['existing_'.$layanan->id => [
                ['id_item' => $material->id_item, 'qty' => '1.5', 'catatan' => 'baru'],
            ]],
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('rme_layanan_materials', [
            'rme_layanan_id' => $layanan->id, 'id_item' => $material->id_item, 'qty' => '1.500', 'catatan' => 'baru',
        ]);
    }

    public function test_invalid_nested_material_rolls_back_new_service_row(): void
    {
        [$doctor, $rme] = $this->fixture('RME-SAME-SAVE-ROLLBACK');
        $this->item('JSA002', 'TINDAKAN: NEBULIZER', 'jasa');
        $notMaterial = $this->item('MAT-SAME-INVALID', 'Not material service', 'jasa');
        $before = $rme->layanan()->count();

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), [
            'keluhan' => 'Keluhan',
            'layanan_id' => [''], 'layanan_key' => ['tmp_invalid'], 'layanan_jenis' => ['tindakan'],
            'layanan_item_id' => ['JSA002'], 'layanan_qty' => [1], 'layanan_catatan' => [''],
            'layanan_material_group_keys' => ['tmp_invalid'],
            'layanan_materials' => ['tmp_invalid' => [['id_item' => $notMaterial->id_item, 'qty' => '1', 'catatan' => '']]],
        ])->assertSessionHasErrors();

        $this->assertSame($before, $rme->layanan()->count());
        $this->assertDatabaseMissing('rme_layanans', ['id_rme' => $rme->id_rme, 'id_item' => 'JSA002']);
        $this->assertDatabaseCount('rme_layanan_materials', 0);
    }

    public function test_nested_material_save_rejects_foreign_service_final_rme_and_wrong_doctor(): void
    {
        [$doctor, $rme, $layanan] = $this->fixture('RME-NESTED-GUARDS');
        $otherDoctor = $this->doctor('RME-NESTED-OTHER');
        $otherPatient = Pasien::create([
            'id_pasien' => 'PSN-RME-NESTED-OTHER', 'no_rm' => 'RM-RME-NESTED-OTHER',
            'nama_pasien' => 'Other', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L',
        ]);
        $otherRme = Rme::create([
            'id_rme' => 'RME-NESTED-OTHER', 'id_pasien' => $otherPatient->id_pasien,
            'id_dokter' => $otherDoctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => Rme::STATUS_CLAIMED,
        ]);
        $foreignService = $otherRme->layanan()->create([
            'id_item' => 'JSA001', 'jenis_layanan' => 'tindakan', 'nama_layanan' => 'Layanan asing', 'qty' => 1, 'tarif' => 1000,
        ]);
        $payload = [
            'keluhan' => 'Keluhan', 'layanan_id' => [$foreignService->id], 'layanan_key' => ['existing_'.$foreignService->id],
            'layanan_jenis' => ['tindakan'], 'layanan_item_id' => ['JSA001'], 'layanan_qty' => [1],
            'layanan_catatan' => [''], 'layanan_material_group_keys' => ['existing_'.$foreignService->id],
            'layanan_materials' => ['existing_'.$foreignService->id => []],
        ];

        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), $payload)
            ->assertSessionHasErrors('layanan_id');
        $this->assertDatabaseHas('rme_layanans', ['id' => $foreignService->id, 'id_rme' => $otherRme->id_rme]);
        $this->assertSame(1, $rme->layanan()->count());

        $ownedPayload = $payload;
        $ownedPayload['layanan_id'] = [$layanan->id];
        $ownedPayload['layanan_key'] = ['existing_'.$layanan->id];
        $ownedPayload['layanan_material_group_keys'] = ['existing_'.$layanan->id];
        $ownedPayload['layanan_materials'] = ['existing_'.$layanan->id => []];
        $this->actingAs($otherDoctor->user)->put(route('dokter.ui.rme.update', $rme), $ownedPayload)
            ->assertSessionHasErrors('rme');
        $this->assertSame('claimed', $rme->fresh()->status_rme);

        $rme->update(['status_rme' => Rme::STATUS_FINAL]);
        $this->actingAs($doctor->user)->put(route('dokter.ui.rme.update', $rme), $ownedPayload)
            ->assertSessionHasErrors('layanan');
        $this->assertSame(1, $rme->layanan()->count());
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
