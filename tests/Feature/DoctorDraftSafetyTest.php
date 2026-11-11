<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Services\EResepService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorDraftSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private Rme $rme;

    private Item $drug;

    private Item $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->doctor = Dokter::create(['id_dokter' => 'DR-SAFE', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $patient = Pasien::create(['id_pasien' => 'PAT-SAFE', 'no_rm' => 'RM-SAFE', 'nama_pasien' => 'Pasien', 'tgl_lahir' => '2000-01-01', 'jenis_kelamin' => 'P', 'alergi' => 'Lama']);
        $this->rme = Rme::create(['id_rme' => 'RME-SAFE', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $this->doctor->id_dokter,
            'status_rme' => 'claimed', 'tgl_kunjungan' => now()->toDateString()]);
        Coa::firstOrCreate(['kode_akun' => '411'], ['nama_akun' => 'Obat', 'tipe' => 'revenue']);
        $this->drug = Item::create(['id_item' => 'DRUG-SAFE', 'nama_item' => 'Obat', 'satuan' => 'tablet', 'tipe_item' => 'obat', 'is_active' => true, 'kode_akun_pendapatan' => '411']);
        $base = \App\Models\Satuan::create(['kode' => 'TABLET', 'nama' => 'Tablet']);
        $this->drug->itemUnits()->create(['satuan_id' => $base->id, 'factor_to_base' => 1, 'is_default' => true]);
        $this->drug->update(['strength_value' => '1', 'strength_unit' => 'MG', 'strength_denominator_unit' => 'TABLET', 'dose_calculation_enabled' => true]);
        $this->service = Item::create(['id_item' => 'SERVICE-SAFE', 'nama_item' => 'Layanan', 'satuan' => 'layanan', 'harga_default' => 12345, 'tipe_item' => 'jasa', 'is_active' => true, 'kode_akun_pendapatan' => '411']);
        $this->actingAs($this->doctor->user);
    }

    public function test_navigation_saves_clinical_services_allergy_without_finalizing_and_reopens_same_prescription(): void
    {
        $payload = ['open_prescription' => 1, 'keluhan' => 'Keluhan baru', 'pemeriksaan' => 'Objective baru', 'assessment' => 'Assessment baru',
            'diagnosis_text' => 'Diagnosis baru', 'tindakan' => 'Plan baru', 'nadi' => 80, 'alergi' => 'Alergi baru',
            'layanan_jenis' => ['lab'], 'layanan_item_id' => [$this->service->id_item], 'layanan_qty' => [2]];
        $this->put(route('dokter.ui.rme.update', $this->rme), $payload)->assertRedirect();
        $rx = EResep::sole();
        $this->assertSame('claimed', $this->rme->refresh()->status_rme);
        foreach (['keluhan', 'pemeriksaan', 'assessment', 'diagnosis_text', 'tindakan'] as $field) {
            $this->assertSame($payload[$field], $this->rme->$field);
        }
        $this->assertEquals(80, $this->rme->nadi);
        $this->assertSame('Alergi baru', $this->rme->pasien->alergi);
        $this->assertDatabaseHas('rme_layanans', ['id_rme' => $this->rme->id_rme, 'id_item' => $this->service->id_item, 'qty' => 2]);
        unset($payload['layanan_jenis'], $payload['layanan_item_id'], $payload['layanan_qty']);
        $this->put(route('dokter.ui.rme.update', $this->rme), $payload)->assertRedirect(route('dokter.ui.eresep.show', $rx));
        $this->assertDatabaseCount('rmes', 1);
        $this->assertDatabaseCount('e_reseps', 1);
    }

    public function test_invalid_navigation_preserves_input_and_creates_nothing(): void
    {
        $this->from(route('dokter.ui.rme.show', $this->rme))->put(route('dokter.ui.rme.update', $this->rme), [
            'open_prescription' => 1, 'keluhan' => 'Tetap di browser', 'nadi' => -1, 'alergi' => 'Baru',
        ])->assertRedirect(route('dokter.ui.rme.show', $this->rme))->assertSessionHasErrors('nadi')->assertSessionHasInput('keluhan', 'Tetap di browser');
        $this->assertDatabaseCount('e_reseps', 0);
        $this->assertNull($this->rme->refresh()->keluhan);
        $this->assertSame('Lama', $this->rme->pasien->alergi);
    }

    public function test_missing_service_selection_is_a_validation_error_before_navigation(): void
    {
        $this->from(route('dokter.ui.rme.show', $this->rme))->put(route('dokter.ui.rme.update', $this->rme), [
            'open_prescription' => 1, 'keluhan' => 'Keep input', 'layanan_jenis' => ['lab'], 'layanan_qty' => [1],
        ])->assertRedirect(route('dokter.ui.rme.show', $this->rme))->assertSessionHasErrors('layanan_item_id')->assertSessionHasInput('keluhan', 'Keep input');
        $this->assertDatabaseCount('e_reseps', 0);
        $this->assertNull($this->rme->refresh()->keluhan);
    }

    public function test_navigation_failure_rolls_back_rme_and_allergy(): void
    {
        $this->mock(EResepService::class)->shouldReceive('createFromFinalRme')->once()->andThrow(new \RuntimeException('Creation failed'));
        $this->put(route('dokter.ui.rme.update', $this->rme), ['open_prescription' => 1, 'keluhan' => 'Baru', 'alergi' => 'Baru'])->assertSessionHasErrors('rme');
        $this->assertNull($this->rme->refresh()->keluhan);
        $this->assertSame('Lama', $this->rme->pasien->alergi);
    }

    public function test_manual_save_clears_allergy_intentionally_but_omission_preserves_it(): void
    {
        $url = route('dokter.ui.rme.update', $this->rme);
        $this->put($url, ['keluhan' => 'Manual'])->assertSessionHasNoErrors();
        $this->assertSame('Lama', $this->rme->pasien->alergi);
        $this->put($url, ['alergi' => 'Baru'])->assertSessionHasNoErrors();
        $this->assertSame('Baru', $this->rme->pasien()->first()->alergi);
        $this->put($url, ['alergi' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->rme->pasien()->first()->alergi);
        $this->assertSame('Manual', $this->rme->refresh()->keluhan);
        $this->assertDatabaseCount('e_reseps', 0);
    }

    public function test_allergy_validation_and_ownership_final_guards_are_preserved(): void
    {
        $url = route('dokter.ui.rme.update', $this->rme);
        foreach ([str_repeat('x', 2001), ['bad']] as $bad) {
            $this->put($url, ['alergi' => $bad])->assertSessionHasErrors('alergi');
        }
        $other = Dokter::create(['id_dokter' => 'OTHER', 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $this->actingAs($other->user)->put($url, ['alergi' => 'Wrong'])->assertSessionHasErrors('rme');
        $this->actingAs($this->doctor->user);
        $this->rme->update(['status_rme' => 'final']);
        $this->put($url, ['alergi' => 'Wrong', 'open_prescription' => 1])->assertSessionHasErrors('rme');
        $this->assertSame('Lama', $this->rme->pasien()->first()->alergi);
        $this->assertDatabaseCount('e_reseps', 0);
    }

    #[DataProvider('racikanActions')]
    public function test_racikan_mutations_preserve_pending_ordinary_header_add_edit_and_removal(string $action): void
    {
        $rx = $this->rx();
        $old = $rx->items()->create($this->itemRow() + ['nama_item_snapshot' => 'Old', 'satuan_snapshot' => 'tablet']);
        $removed = $rx->items()->create($this->itemRow() + ['nama_item_snapshot' => 'Remove', 'satuan_snapshot' => 'tablet']);
        $racikan = $this->racikan($rx);
        $draft = ['ordinary_items_submitted' => 1, 'draft_revision' => app(EResepService::class)->draftRevision($rx),
            'tgl_eresep' => '2026-10-01', 'catatan' => 'Header baru', 'items' => [
                ['id' => $old->id, 'id_item' => $this->drug->id_item, 'qty' => 7, 'dosis' => 'Baru'], $this->itemRow(),
            ]];
        $payload = $this->racikanPayload() + ['draft' => $draft];
        $route = route('dokter.ui.eresep.racikan.'.$action, $action === 'store' ? [$rx] : [$rx, $racikan]);
        $method = ['store' => 'postJson', 'update' => 'putJson', 'destroy' => 'deleteJson'][$action];
        $this->$method($route, $payload)->assertOk();
        $this->assertSame('Header baru', $rx->refresh()->catatan);
        $this->assertSame('2026-10-01', $rx->tgl_eresep->toDateString());
        $this->assertSame(7, $old->refresh()->qty);
        $this->assertSame('Baru', $old->dosis);
        $this->assertDatabaseMissing('e_resep_items', ['id' => $removed->id]);
        $this->assertCount(2, $rx->items()->get());
        // Replaying a response-lost browser request cannot create duplicate ordinary rows or racikan.
        $count = $rx->racikans()->count();
        if ($action !== 'destroy') {
            $this->$method($route, $payload)->assertStatus(422);
            $this->assertCount(2, $rx->items()->get());
            $this->assertSame($count, $rx->racikans()->count());
        }
    }

    public static function racikanActions(): array
    {
        return [['store'], ['update'], ['destroy']];
    }

    public function test_response_lost_racikan_retry_without_ordinary_changes_is_rejected(): void
    {
        $rx = $this->rx();
        $payload = $this->racikanPayload() + ['draft' => [
            'ordinary_items_submitted' => 1, 'draft_revision' => app(EResepService::class)->draftRevision($rx),
        ]];
        $url = route('dokter.ui.eresep.racikan.store', $rx);
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertSame(1, $rx->racikans()->count());
        $this->assertDatabaseCount('e_resep_items', 0);
    }

    public function test_unchanged_allergy_does_not_write_patient_again(): void
    {
        $before = $this->rme->pasien()->first()->getRawOriginal('updated_at');
        $this->travel(10)->seconds();
        $this->put(route('dokter.ui.rme.update', $this->rme), ['alergi' => 'Lama', 'keluhan' => 'Changed RME'])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->rme->pasien()->first()->getRawOriginal('updated_at'));
    }

    public function test_invalid_ordinary_blocks_racikan_and_keeps_persisted_state(): void
    {
        $rx = $this->rx();
        $this->postJson(route('dokter.ui.eresep.racikan.store', $rx), $this->racikanPayload() + ['draft' => [
            'catatan' => 'Must rollback', 'ordinary_items_submitted' => 1, 'items' => [['id_item' => $this->drug->id_item, 'qty' => 0]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.qty');
        $this->assertNull($rx->refresh()->catatan);
        $this->assertDatabaseCount('e_resep_racikans', 0);
        $this->assertDatabaseCount('e_resep_items', 0);
    }

    public function test_racikan_failure_rolls_back_pending_ordinary_save(): void
    {
        $rx = $this->rx();
        $payload = $this->racikanPayload();
        $payload['ingredients'][0]['id_item'] = 'MISSING';
        $this->postJson(route('dokter.ui.eresep.racikan.store', $rx), $payload + ['draft' => [
            'ordinary_items_submitted' => 1, 'catatan' => 'Rollback', 'items' => [$this->itemRow()],
        ]])->assertUnprocessable();
        $this->assertNull($rx->refresh()->catatan);
        $this->assertDatabaseCount('e_resep_items', 0);
        $this->assertDatabaseCount('e_resep_racikans', 0);
    }

    public function test_explicit_empty_collection_deletes_but_omitted_collection_preserves(): void
    {
        $rx = $this->rx();
        $rx->items()->create($this->itemRow());
        $this->put(route('dokter.ui.eresep.update', $rx), ['catatan' => 'Preserve'])->assertSessionHasNoErrors();
        $this->assertCount(1, $rx->items()->get());
        $this->postJson(route('dokter.ui.eresep.racikan.store', $rx), $this->racikanPayload())->assertOk();
        $this->assertCount(1, $rx->items()->get());
        $this->put(route('dokter.ui.eresep.update', $rx), ['ordinary_items_submitted' => 1])->assertSessionHasNoErrors();
        $this->assertCount(0, $rx->items()->get());
        $rx->items()->create($this->itemRow());
        $this->postJson(route('dokter.ui.eresep.racikan.store', $rx), $this->racikanPayload() + ['draft' => ['ordinary_items_submitted' => 1]])->assertOk();
        $this->assertCount(0, $rx->items()->get());
    }

    public function test_final_rme_hides_mutation_controls_but_final_prescription_remains_viewable(): void
    {
        $rx = $this->rx();
        $this->rme->update(['status_rme' => 'final']);
        $this->get(route('dokter.ui.eresep.show', $rx))->assertOk()->assertDontSee('id="eresep-form"', false)->assertDontSee('Simpan Racikan')->assertDontSee('Finalisasi e-Resep');
        $this->put(route('dokter.ui.eresep.update', $rx), ['catatan' => 'Blocked'])->assertSessionHasErrors('eresep');
        $rx->forceFill(['status_eresep' => 'final'])->save();
        $this->get(route('dokter.ui.eresep.show', $rx))->assertOk()->assertSee('Cetak Resep');
        $this->get(route('dokter.ui.rme.show', $this->rme))->assertOk()->assertSee('Buka e-Resep')->assertDontSee('name="open_prescription"', false);
    }

    public function test_validation_render_restores_new_unsaved_ordinary_rows(): void
    {
        $rx = $this->rx();
        $this->from(route('dokter.ui.eresep.show', $rx))->put(route('dokter.ui.eresep.update', $rx), [
            'ordinary_items_submitted' => 1, 'items' => [['nama_item' => 'Belum tersimpan', 'qty' => 0]],
        ])->assertSessionHasErrors();
        $this->get(route('dokter.ui.eresep.show', $rx))->assertOk()->assertSee('Belum tersimpan');
    }

    #[DataProvider('prescriptionStates')]
    public function test_explicit_rme_finalization_keeps_prescription_requirements(?string $status, bool $allowed): void
    {
        if ($status !== null) {
            $this->rx()->forceFill(['status_eresep' => $status])->save();
        }
        $response = $this->post(route('dokter.ui.rme.finalize', $this->rme), ['keluhan' => 'Klinis', 'diagnosis_text' => 'Diagnosis']);
        if ($allowed) {
            $response->assertSessionHasNoErrors();
        } else {
            $response->assertSessionHasErrors('rme');
        }
        $this->assertSame($allowed ? 'final' : 'claimed', $this->rme->refresh()->status_rme);
    }

    public static function prescriptionStates(): array
    {
        return [[null, true], ['draft', false], ['final', true]];
    }

    public function test_rme_form_submits_allergy_and_navigation_through_shared_save(): void
    {
        $this->get(route('dokter.ui.rme.show', $this->rme))->assertOk()
            ->assertSee('form="rme-draft-form" name="open_prescription"', false)
            ->assertSee('name="alergi" form="rme-draft-form"', false)
            ->assertSee('Simpan Rekam Medis')->assertSee('Finalisasi RME')
            ->assertDontSee('Simpan alergi pasien');
    }

    public function test_browser_coordinator_blocks_dirty_other_racikan_and_finalization_and_keeps_input_on_failure(): void
    {
        $blade = file_get_contents(resource_path('views/dokter/ui/eresep_show.blade.php'));
        preg_match('/<script>\s*(\(\(\) => \{\s*const ordinary =.*?\}\)\(\);)\s*<\/script>/s', $blade, $match);
        $this->assertNotEmpty($match[1] ?? null);
        $harness = <<<'JS'
const assert = require('node:assert/strict');
const vm = require('node:vm');
class Form {
    constructor(entries, dataset = {}) { this.entries = entries; this.defaults = entries.map(pair => [...pair]); this.dataset = dataset; this.handlers = []; }
    addEventListener(type, callback) { if (type === 'submit') this.handlers.push(callback); }
    cloneNode() { const copy = new Form(this.entries.map(pair => [...pair]), {...this.dataset}); copy.defaults = this.defaults.map(pair => [...pair]); return copy; }
    reset() { this.entries = this.defaults.map(pair => [...pair]); }
    querySelector(selector) { const name = selector.match(/^\[name="([^"]+)"\]$/)?.[1]; const entry = this.entries.find(([key]) => key === name); return entry ? {value: entry[1]} : null; }
    reportValidity() { return true; }
    async submit() { const event = { prevented: false, preventDefault() { this.prevented = true; } }; for (const callback of this.handlers) await callback(event); return event; }
}
class Data {
    constructor(form) { this.data = [...form.entries.map(pair => [...pair])]; }
    entries() { return this.data[Symbol.iterator](); }
    forEach(callback) { this.data.forEach(([key, value]) => callback(value, key)); }
    append(key, value) { this.data.push([key, value]); }
}
const ordinary = new Form([['_token', 'csrf'], ['_method', 'PUT'], ['ordinary_items_submitted', '1'], ['items[0][id_item]', 'DRUG'], ['items[0][qty]', '2']]);
const first = new Form([['nama_racikan', 'First']], {racikanId: 'A'});
const second = new Form([['nama_racikan', 'Second']], {racikanId: 'B'});
const add = new Form([['nama_racikan', '']], {});
const deletion = new Form([['_method', 'DELETE']], {racikanDelete: 'A'});
const finalize = new Form([]);
const feedback = {textContent: '', classList: {remove() {}}, scrollIntoView() {}};
const controls = [{disabled: false}, {disabled: true}];
let calls = [], reloads = 0, success = false;
const document = {
    getElementById(id) { return {'eresep-form': ordinary, 'eresep-finalize-form': finalize, 'draft-action-error': feedback}[id]; },
    querySelectorAll(selector) { return selector === '[data-racikan-form]' ? [first, second, add] : selector === '[data-racikan-delete]' ? [deletion] : controls; }
};
const context = {document, FormData: Data, confirm: () => true, window: {location: {reload() {reloads++;}}},
    fetch: async (url, options) => { calls.push(options); return {ok: success, json: async () => success ? {message: 'Saved'} : {errors: {'items.0.qty': ['Jumlah tidak valid']}}}; }};
vm.runInNewContext(COORDINATOR, context);
(async () => {
    second.entries[0][1] = 'Dirty second';
    await first.submit(); assert.equal(calls.length, 0); assert.match(feedback.textContent, /Second.*\(B\)/); assert.match(feedback.textContent, /Batalkan Perubahan/);
    assert.equal((await finalize.submit()).prevented, true);
    assert.equal((await ordinary.submit()).prevented, true);
    second.entries[0][1] = 'Second';
    await first.submit(); assert.equal(calls.length, 1); assert.equal(reloads, 0);
    assert.match(feedback.textContent, /Jumlah tidak valid/);
    assert.equal(ordinary.entries[4][1], '2'); assert.equal(controls[0].disabled, false); assert.equal(controls[1].disabled, true);
    assert.ok(calls[0].body.data.some(([key, value]) => key === 'draft[items][0][id_item]' && value === 'DRUG'));
    assert.ok(!calls[0].body.data.some(([key]) => key === 'draft[_method]'));
    // New-racikan edits are also protected during finalization.
    add.entries[0][1] = 'Unsaved new'; assert.equal((await finalize.submit()).prevented, true);
    add.entries[0][1] = '';
    // A delete can discard its own racikan, but still saves ordinary/header before reload.
    first.entries[0][1] = 'Dirty own'; success = true;
    await deletion.submit(); assert.equal(calls.length, 2); assert.equal(reloads, 1);
    assert.ok(calls[1].body.data.some(([key, value]) => key === '_method' && value === 'DELETE'));
    assert.equal((await finalize.submit()).prevented, true); // Still warns about unsaved racikan state.
    console.log('coordinator assertions passed');
})().catch(error => {console.error(error); process.exitCode = 1;});
JS;
        $script = 'const COORDINATOR = '.json_encode($match[1]).";\n".$harness;
        $process = new \Symfony\Component\Process\Process(['node']);
        $process->setInput($script)->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('coordinator assertions passed', $process->getOutput());
    }

    private function rx(): EResep
    {
        return app(EResepService::class)->createFromFinalRme($this->rme, $this->doctor);
    }

    private function itemRow(): array
    {
        return ['id_item' => $this->drug->id_item, 'qty' => 2];
    }

    private function racikan(EResep $rx): \App\Models\EResepRacikan
    {
        $p = $this->racikanPayload();

        return app(EResepService::class)->createRacikan($rx, $this->doctor, $p, $p['ingredients']);
    }

    private function racikanPayload(): array
    {
        return ['nama_racikan' => 'Puyer', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus',
            'ingredients' => [['id_item' => $this->drug->id_item, 'dose_value' => '0.25', 'dose_unit' => 'MG']]];
    }
}
