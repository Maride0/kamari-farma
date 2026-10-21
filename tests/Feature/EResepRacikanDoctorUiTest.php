<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EResepRacikanDoctorUiTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_owner_can_open_draft_racikan_ui_and_create_multiple_ingredients(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.eresep.show', $eresep))
            ->assertOk()
            ->assertSee('Obat Racikan')
            ->assertSee('+ Tambah Racikan')
            ->assertSee('<details data-add-racikan>', false)
            ->assertDontSee('<details data-add-racikan open', false)
            ->assertSee('data-cancel-racikan', false);

        $response = $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $eresep), [
            'nama_racikan' => 'Puyer Anak',
            'qty_hasil' => '10',
            'satuan_hasil_snapshot' => 'bungkus',
            'aturan_pakai' => '3x sehari 1 bungkus',
            'ingredients' => [
                ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => '0.5', 'satuan_snapshot' => 'tablet'],
                ['id_item' => $items[1]->id_item, 'dose_unit' => 'MG', 'dose_value' => '2', 'satuan_snapshot' => 'tablet'],
            ],
        ]);

        $response->assertRedirect();
        $this->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('Puyer Anak')->assertSee('Simpan Racikan')
            ->assertSee('<details data-add-racikan>', false)
            ->assertDontSee('<details data-add-racikan open', false);
        $this->assertDatabaseCount('e_resep_racikans', 1);
        $this->assertDatabaseCount('e_resep_racikan_ingredients', 2);
        $this->assertDatabaseHas('e_resep_racikan_ingredients', ['qty' => '0.500', 'satuan_snapshot' => 'TABLET']);
    }

    public function test_final_racikan_is_presented_read_only_and_other_doctor_is_forbidden(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $racikan = app(\App\Services\EResepService::class)->createRacikan($eresep, $doctor, [
            'nama_racikan' => 'Puyer', 'qty_hasil' => 10, 'satuan_hasil' => 'bungkus',
        ], [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => '0.5', 'satuan' => 'tablet']]);
        $eresep->forceFill(['status_eresep' => 'final'])->save();

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.eresep.show', $eresep))
            ->assertOk()
            ->assertSee('Puyer')
            ->assertSee('0.5 TABLET')
            ->assertDontSee('Simpan Racikan')
            ->assertDontSee('Hapus Racikan')
            ->assertDontSee('data-add-racikan', false)
            ->assertDontSee('data-cancel-racikan', false);

        $other = $this->doctor('OTHER');
        $this->actingAs($other->user)->put(route('dokter.ui.eresep.racikan.update', [$eresep, $racikan]), [
            'nama_racikan' => 'Tidak boleh', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'bungkus',
            'ingredients' => [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1, 'satuan_snapshot' => 'tablet']],
        ])->assertForbidden();
    }

    public function test_racikan_from_another_eresep_cannot_be_mutated_through_parent_tampering(): void
    {
        [$doctor, $first, $items] = $this->prescription();
        $secondRme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(), 'id_pasien' => $first->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(), 'status_rme' => Rme::STATUS_CLAIMED,
        ]);
        $second = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(), 'id_rme' => $secondRme->id_rme,
            'id_pasien' => $first->id_pasien, 'tgl_eresep' => now()->toDateString(), 'status_eresep' => 'draft',
        ]);
        $racikan = app(\App\Services\EResepService::class)->createRacikan($first, $doctor, [
            'nama_racikan' => 'Asli', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus',
        ], [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1, 'satuan' => 'tablet']]);

        $this->actingAs($doctor->user)->put(route('dokter.ui.eresep.racikan.update', [$second, $racikan]), [
            'nama_racikan' => 'Pindah', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'bungkus',
            'ingredients' => [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1, 'satuan_snapshot' => 'tablet']],
        ])->assertNotFound();

        $this->assertDatabaseHas('e_resep_racikans', ['id_racikan' => $racikan->id_racikan, 'id_eresep' => $first->id_eresep, 'nama_racikan' => 'Asli']);
    }

    public function test_racikan_only_and_mixed_prescriptions_finalize_through_the_doctor_ui(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $payload = [
            'nama_racikan' => 'Puyer UI', 'qty_hasil' => '10', 'satuan_hasil_snapshot' => 'bungkus',
            'ingredients' => [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => '0.5', 'satuan_snapshot' => 'tablet']],
        ];
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $eresep), $payload)->assertRedirect();
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.finalize', $eresep), [
            'tgl_eresep' => now()->toDateString(), 'catatan' => '',
        ])->assertRedirect();
        $this->assertSame('final', $eresep->refresh()->status_eresep);
        $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.show', $eresep))->assertOk()->assertSee('Puyer UI')->assertDontSee('Tambah Racikan');

        [$doctor, $mixed, $items] = $this->prescription();
        EResepItem::create([
            'id_eresep' => $mixed->id_eresep, 'id_item' => $items[0]->id_item, 'nama_item_snapshot' => $items[0]->nama_item,
            'satuan_snapshot' => 'tablet', 'qty' => 1,
        ]);
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $mixed), [
            'nama_racikan' => 'Campur', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'kapsul',
            'ingredients' => [['id_item' => $items[1]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1, 'satuan_snapshot' => 'tablet']],
        ])->assertRedirect();
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.finalize', $mixed), [
            'tgl_eresep' => now()->toDateString(), 'catatan' => '',
            'items' => [['id' => EResepItem::where('id_eresep', $mixed->id_eresep)->value('id'), 'id_item' => $items[0]->id_item, 'qty' => 1]],
        ])->assertRedirect();
        $this->assertSame('final', $mixed->refresh()->status_eresep);
    }

    public function test_racikan_forms_show_quantity_with_fixed_bungkus_instead_of_editable_unit(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        app(\App\Services\EResepService::class)->createRacikan($eresep, $doctor, [
            'nama_racikan' => 'Puyer', 'qty_hasil' => 10,
        ], [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => '0.25']]);
        $response = $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('Jumlah Racikan')->assertDontSee('Jumlah Hasil')->assertDontSee('Satuan Hasil');
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(2, $xpath->query('//label[normalize-space(.)="Jumlah Racikan"]')->length);
        $this->assertSame(0, $xpath->query('//input[@name="satuan_hasil_snapshot" and not(@type="hidden")]')->length);
        $this->assertSame(2, $xpath->query('//input[@name="satuan_hasil_snapshot" and @type="hidden" and @value="bungkus"]')->length);
        $this->assertSame(2, $xpath->query('//input[@name="qty_hasil"][@step="0.001"]/following-sibling::span[normalize-space(.)="bungkus"]')->length);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outputUnits')]
    public function test_create_and_update_ignore_client_output_units_without_changing_decimal_quantity(mixed $unit): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $payload = ['nama_racikan' => 'Puyer', 'qty_hasil' => '10.250',
            'ingredients' => [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => '0.25', 'satuan_snapshot' => 'tablet']]];
        if ($unit !== null) {
            $payload['satuan_hasil_snapshot'] = $unit;
        }
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $eresep), $payload)->assertSessionHasNoErrors();
        $racikan = $eresep->racikans()->sole();
        $this->assertSame('bungkus', $racikan->satuan_hasil_snapshot);
        $this->assertSame('10.250', $racikan->qty_hasil);
        $this->assertSame('0.250000000000', $racikan->ingredients()->sole()->qty);
        $racikan->update(['satuan_hasil_snapshot' => 'legacy-unit']);
        $payload['qty_hasil'] = '10.500';
        $this->put(route('dokter.ui.eresep.racikan.update', [$eresep, $racikan]), $payload)->assertSessionHasNoErrors();
        $this->assertSame('bungkus', $racikan->refresh()->satuan_hasil_snapshot);
        $this->assertSame('10.500', $racikan->qty_hasil);
        // The service also enforces the unit for callers outside the UI controller.
        $service = app(\App\Services\EResepService::class);
        $created = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'Direct', 'qty_hasil' => 1, 'satuan_hasil' => 'botol'], $payload['ingredients']);
        $this->assertSame('bungkus', $created->satuan_hasil_snapshot);
        $service->updateRacikan($created, $doctor, ['satuan_hasil_snapshot' => 'kapsul'], $payload['ingredients']);
        $this->assertSame('bungkus', $created->refresh()->satuan_hasil_snapshot);
    }

    public static function outputUnits(): array
    {
        return [[null], ['kapsul'], ['BUNGKUS'], [''], [['untrusted']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('displayQuantities')]
    public function test_quantity_presentation_trims_zeroes_and_preserves_historical_values(string $stored, string $input, string $display): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $racikan = app(\App\Services\EResepService::class)->createRacikan($eresep, $doctor, [
            'nama_racikan' => 'Puyer', 'qty_hasil' => $stored,
        ], [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => '0.25']]);
        $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('name="qty_hasil" value="'.$input.'"', false);
        $this->assertSame($stored, $racikan->refresh()->qty_hasil);
        // Simulate an existing historical snapshot; viewing must not canonicalize it.
        $racikan->update(['satuan_hasil_snapshot' => 'kapsul']);
        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $before = $racikan->refresh()->getAttributes();
        $this->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('Jumlah Racikan: '.$display.' kapsul')->assertDontSee('Simpan Racikan');
        $this->assertSame($before, $racikan->refresh()->getAttributes());
    }

    public static function displayQuantities(): array
    {
        return [['10.000', '10', '10'], ['1.000', '1', '1'], ['10.500', '10.5', '10,5'], ['10.250', '10.25', '10,25'], ['0.001', '0.001', '0,001']];
    }

    public function test_clinical_entry_uses_item_specific_base_units_and_preserves_per_output_quantity_and_notes(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $items[0]->update(['nama_item' => 'Paracetamol 500 mg', 'satuan' => 'strip']);
        foreach ([$items[0], $items[1]] as $i => $item) {
            $item->update(['strength_value' => null, 'strength_unit' => null, 'strength_denominator_unit' => null, 'dose_calculation_enabled' => false]);
            $item->itemUnits()->delete();
            foreach ([[$i === 0 ? 'tablet' : 'kaplet', 1, false], ['strip', 10, true]] as [$code, $factor, $default]) {
                $unit = \App\Models\Satuan::firstOrCreate(['kode' => $code], ['nama' => $code]);
                \App\Models\ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => $factor, 'is_default' => $default]);
            }
        }
        $this->actingAs($doctor->user)->getJson(route('dokter.ui.items.search', ['q' => 'Paracetamol']))
            ->assertOk()->assertJsonPath('0.racikan_unit', 'tablet');
        $payload = ['nama_racikan' => 'Puyer Demam', 'qty_hasil' => 10, 'ingredients' => [
            ['id_item' => $items[0]->id_item, 'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'dosis' => 'Catatan lama', 'catatan_item' => 'Catatan tambahan lama'],
            ['id_item' => $items[1]->id_item, 'qty' => '0.25', 'satuan_snapshot' => 'kaplet'],
        ]];
        $group = EResepRacikan::create(['id_racikan' => 'LEGACY-CLINICAL', 'id_eresep' => $eresep->id_eresep, 'nama_racikan' => 'Puyer Demam', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
        foreach ($payload['ingredients'] as $i => &$data) {
            $row = $group->ingredients()->create($data + ['nama_item_snapshot' => $items[$i]->nama_item, 'urutan' => $i + 1]);
            $data['ingredient_id'] = $row->id;
        }
        unset($data);
        $html = $this->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('Jumlah per Bungkus')->assertSee('Catatan Bahan')->assertSee('Opsional')
            ->assertSee('Catatan lama')->assertSee('Catatan tambahan lama')->assertDontSee('Dosis/Catatan Bahan')->assertDontSee('Setara 250 mg')->getContent();
        $dom = new \DOMDocument; @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@data-racikan-id="'.$group->id_racikan.'"]')->item(0);
        $this->assertSame(2, $xpath->query('.//input[@data-racikan-unit and @readonly]', $form)->length);
        $this->assertSame('tablet', $xpath->query('.//input[@data-racikan-unit]', $form)->item(0)->getAttribute('value'));
        $this->assertSame('kaplet', $xpath->query('.//input[@data-racikan-unit]', $form)->item(1)->getAttribute('value'));
        $this->put(route('dokter.ui.eresep.racikan.update', [$eresep, $group]), $payload)->assertSessionHasNoErrors();
        $first = $group->ingredients()->orderBy('urutan')->first();
        $this->assertSame('0.500', $first->qty);
        $this->assertSame('tablet', $first->satuan_snapshot);
        $this->assertSame('Catatan lama', $first->dosis);
        $this->assertSame('Catatan tambahan lama', $first->catatan_item);
        $doctor->update(['nomor_izin_praktik' => 'SIP-CLINICAL']);
        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $this->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('Komposisi per bungkus:')->assertSee('0.500 tablet')->assertSee('Catatan Bahan: Catatan lama')
            ->assertSee(route('dokter.ui.eresep.print', $eresep), false)->assertDontSee('Simpan Racikan');
        $document = app(\App\Services\PrescriptionPrintPresenter::class)->present($eresep, $doctor);
        $this->assertSame('0.5', $document['compounds'][0]['ingredients'][0]['quantity']);
        $this->assertSame('tablet', $document['compounds'][0]['ingredients'][0]['unit']);
        $pdfHtml = view('dokter.ui.eresep_pdf', $document)->render();
        $this->assertStringContainsString('Komposisi per bungkus:', $pdfHtml);
        $this->assertStringContainsString('Paracetamol 500 mg — 0.5 tablet', $pdfHtml);
        $this->get(route('dokter.ui.eresep.print', $eresep))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidClinicalUnits')]
    public function test_forged_nonclinical_unit_is_rejected_atomically_for_tablet_medicine(string $invalidUnit): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $group = EResepRacikan::create(['id_racikan' => 'LEGACY-BAD-UNIT', 'id_eresep' => $eresep->id_eresep, 'nama_racikan' => 'Legacy', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
        $row = $group->ingredients()->create(['id_item' => $items[0]->id_item, 'qty' => '0.5', 'satuan_snapshot' => 'tablet']);
        $this->actingAs($doctor->user)->put(route('dokter.ui.eresep.racikan.update', [$eresep, $group]), [
            'nama_racikan' => 'Invalid', 'qty_hasil' => 10,
            'ingredients' => [['ingredient_id' => $row->id, 'id_item' => $items[0]->id_item, 'qty' => '0.5', 'satuan_snapshot' => $invalidUnit]],
        ])->assertSessionHasErrors('racikan');
        $this->assertSame('tablet', $row->fresh()->satuan_snapshot);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidClinicalQuantities')]
    public function test_invalid_clinical_quantity_is_rejected_without_creating_records(string $qty): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $eresep), [
            'nama_racikan' => 'Invalid quantity', 'qty_hasil' => 10,
            'ingredients' => [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => $qty]],
        ])->assertSessionHasErrors('racikan');
        $this->assertDatabaseCount('e_resep_racikans', 0);
    }

    public static function invalidClinicalQuantities(): array
    {
        return [['0'], ['-0.25'], ['not-a-number']];
    }

    public static function invalidClinicalUnits(): array
    {
        return [['mg'], ['strip'], ['kaplet']];
    }

    public function test_conflicting_base_mappings_require_review_instead_of_arbitrary_selection(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $items[0]->update(['strength_value' => null, 'strength_unit' => null, 'strength_denominator_unit' => null, 'dose_calculation_enabled' => false]);
        $items[0]->itemUnits()->delete();
        foreach (['tablet', 'kaplet'] as $code) {
            $unit = \App\Models\Satuan::firstOrCreate(['kode' => $code], ['nama' => $code]);
            \App\Models\ItemUnit::create(['id_item' => $items[0]->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => 1, 'is_default' => $code === 'tablet']);
        }
        $this->assertNull(app(\App\Services\RacikanClinicalUnitService::class)->code($items[0]->fresh()));
    }

    public function test_legacy_draft_unit_is_not_silently_replaced_and_final_history_remains_readable(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $group = \App\Models\EResepRacikan::create(['id_racikan' => 'LEGACY-UNIT', 'id_eresep' => $eresep->id_eresep, 'nama_racikan' => 'Legacy', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
        $ingredient = $group->ingredients()->create(['id_item' => $items[0]->id_item, 'qty' => '0.5', 'satuan_snapshot' => 'mg', 'dosis' => 'Legacy note']);
        $before = $ingredient->fresh()->getAttributes();
        $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('Satuan tersimpan dipertahankan.')->assertSee('Legacy note');
        $this->assertSame($before, $ingredient->fresh()->getAttributes());
        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $this->get(route('dokter.ui.eresep.show', $eresep))->assertOk()->assertSee('0.500 mg')->assertDontSee('Simpan Racikan');
        $this->assertSame($before, $ingredient->fresh()->getAttributes());
    }

    private function prescription(): array
    {
        $doctor = $this->doctor('OWNER');
        $patient = Pasien::create([
            'id_pasien' => 'PSN-'.$this->nextId(), 'no_rm' => 'RM-'.$this->nextId(), 'nama_pasien' => 'Pasien '.$this->nextId(),
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L',
        ]);
        $rme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(), 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(), 'status_rme' => Rme::STATUS_CLAIMED,
        ]);
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(), 'id_rme' => $rme->id_rme, 'id_pasien' => $patient->id_pasien,
            'tgl_eresep' => now()->toDateString(), 'status_eresep' => 'draft',
        ]);
        Coa::firstOrCreate(['kode_akun' => 'E3-REV'], ['nama_akun' => 'E3 test', 'tipe' => 'revenue']);
        $items = collect(['A', 'B'])->map(fn ($suffix) => Item::create([
            'id_item' => 'ITEM-'.$suffix.'-'.$this->nextId(), 'nama_item' => 'Obat '.$suffix, 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 100, 'kode_akun_pendapatan' => 'E3-REV', 'is_active' => true,
        ]))->all();

        foreach ($items as $item) {
            $unit = \App\Models\Satuan::firstOrCreate(['kode' => 'TABLET'], ['nama' => 'Tablet']);
            $item->itemUnits()->create(['satuan_id' => $unit->id, 'factor_to_base' => 1, 'is_default' => true]);
            $item->update(['strength_value' => '1', 'strength_unit' => 'MG', 'strength_denominator_unit' => 'TABLET', 'dose_calculation_enabled' => true]);
        }

        return [$doctor, $eresep, $items];
    }

    private function doctor(string $suffix): Dokter
    {
        $user = \App\Models\User::factory()->create(['role' => 'dokter', 'status' => 'active', 'email_verified_at' => now()]);
        return Dokter::create(['id_dokter' => 'DR-'.$suffix.'-'.$this->nextId(), 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT);
    }
}
