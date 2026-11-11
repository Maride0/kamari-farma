<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\Rme;
use App\Models\User;
use App\Services\EResepService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\EResepEditingSchema;
use Tests\TestCase;

class EResepEditingTest extends TestCase
{
    private Dokter $doctor;

    private EResep $prescription;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        EResepEditingSchema::create();
        $user = User::factory()->create(['role' => 'dokter', 'status' => 'active']);
        $this->doctor = Dokter::create(['id_dokter' => 'D1', 'user_id' => $user->id]);
        DB::table('pasiens')->insert(['id_pasien' => 'P', 'nama_pasien' => 'Fixture', 'no_rm' => 'RM']);
        $rme = Rme::create(['id_rme' => 'R', 'id_pasien' => 'P', 'id_dokter' => 'D1', 'tgl_kunjungan' => '2026-10-30', 'status_rme' => Rme::STATUS_CLAIMED]);
        $this->prescription = app(EResepService::class)->createFromFinalRme($rme, $this->doctor);
        foreach (['A', 'B', 'C', 'D'] as $id) {
            DB::table('items')->insert(['id_item' => $id, 'nama_item' => 'Medicine '.$id, 'tipe_item' => 'obat', 'satuan' => 'tablet', 'is_active' => true]);
        }
        $this->actingAs($user);
    }

    public static function medicineCounts(): array
    {
        return [[1], [2], [3]];
    }

    #[DataProvider('medicineCounts')]
    public function test_create_and_edit_multiple_medicines_with_stable_ids_and_units(int $count): void
    {
        $this->save(array_map(fn ($id) => ['id_item' => $id, 'qty' => 1], array_slice(['A', 'B', 'C'], 0, $count)))->assertSessionHasNoErrors();
        $rows = $this->rows();
        $payload = array_values($rows);
        foreach ($payload as $i => &$row) {
            $row['qty'] = 10 + $i;
            $row['dosis'] = 'Dosis '.$i;
        }
        unset($row);
        $this->save($payload)->assertSessionHasNoErrors();
        $updated = $this->rows();
        $this->assertSame(array_keys($rows), array_keys($updated));
        $this->assertSame(range(10, 9 + $count), array_column($updated, 'qty'));
        $this->assertSame(array_column($rows, 'satuan_snapshot'), array_column($updated, 'satuan_snapshot'));
    }

    public function test_edit_second_only_then_remove_it_preserving_other_rows_with_sparse_reordered_indexes(): void
    {
        $this->save([['id_item' => 'A', 'qty' => 1], ['id_item' => 'B', 'qty' => 2], ['id_item' => 'C', 'qty' => 3]])->assertSessionHasNoErrors();
        $before = array_values($this->rows());
        $payload = $before;
        $payload[1]['qty'] = 22;
        $this->save([9 => $payload[2], 2 => $payload[1], 17 => $payload[0]])->assertSessionHasNoErrors();
        $after = array_values($this->rows());
        $this->assertSame($before[0], $after[0]);
        $this->assertSame($before[2], $after[2]);
        $this->assertSame(22, $after[1]['qty']);
        $this->save([8 => $after[2], 3 => $after[0]])->assertSessionHasNoErrors();
        $this->assertSame([$after[0]['id'] => $after[0], $after[2]['id'] => $after[2]], $this->rows());
    }

    public function test_multiple_new_rows_without_ids_can_share_the_same_medicine(): void
    {
        $this->save([0 => ['id' => null, 'id_item' => 'A', 'qty' => 1], 5 => ['id' => '', 'id_item' => 'A', 'qty' => 2]])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->rows());
        $this->assertSame([1, 2], array_column($this->rows(), 'qty'));
    }

    public static function invalidIds(): array
    {
        return [['duplicate'], ['foreign'], ['nonexistent']];
    }

    #[DataProvider('invalidIds')]
    public function test_invalid_ids_reject_atomically_through_http_and_direct_service(string $kind): void
    {
        $this->save([['id_item' => 'A', 'qty' => 1], ['id_item' => 'B', 'qty' => 2], ['id_item' => 'C', 'qty' => 3]])->assertSessionHasNoErrors();
        $payload = array_values($this->rows());
        $foreign = $this->foreignRow();
        $payload[0]['qty'] = 99;
        $payload[1]['id'] = match ($kind) {
            'duplicate' => (string) $payload[0]['id'],
            'foreign' => $foreign->id,
            'nonexistent' => 999999,
        };
        unset($payload[2]); // An invalid save must not delete this omitted row.
        $before = $this->state();
        $this->save($payload, ['catatan' => 'Must not change'])->assertSessionHasErrors('items.1.id');
        $this->assertSame($before, $this->state());
        try {
            app(EResepService::class)->updateDraft($this->prescription, $this->doctor, ['catatan' => 'Must not change'], $payload);
            $this->fail('Direct service must reject invalid identities too.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($kind === 'duplicate' ? 'duplikat' : 'tidak ditemukan', $exception->getMessage());
        }
        $this->assertSame($before, $this->state());
    }

    public function test_nested_racikan_request_scopes_ids_to_the_same_prescription_and_rolls_back_all_changes(): void
    {
        $this->save([['id_item' => 'A', 'qty' => 1], ['id_item' => 'B', 'qty' => 2]])->assertSessionHasNoErrors();
        $rows = array_values($this->rows());
        $foreign = $this->foreignRow();
        $before = $this->state();
        $response = $this->postJson(route('dokter.ui.eresep.racikan.store', $this->prescription), [
            'nama_racikan' => 'New', 'qty_hasil' => 1,
            'ingredients' => [['id_item' => 'A', 'dose_value' => '1', 'dose_unit' => 'MG']],
            'draft' => ['ordinary_items_submitted' => 1, 'catatan' => 'Must not change', 'items' => [$rows[0], array_merge($rows[1], ['id' => $foreign->id])]],
        ]);
        $response->assertUnprocessable()->assertJsonValidationErrors('items.1.id');
        $this->assertSame($before, $this->state());
        $this->assertDatabaseCount('e_resep_racikans', 0);
    }

    public function test_nested_racikan_save_accepts_owned_rows_and_keeps_ordinary_ids_stable(): void
    {
        $this->save([['id_item' => 'A', 'qty' => 1], ['id_item' => 'B', 'qty' => 2]])->assertSessionHasNoErrors();
        $rows = array_values($this->rows());
        $rows[1]['qty'] = 8;
        // The structured medicine master is isolated fixture data only.
        DB::table('items')->where('id_item', 'A')->update(['strength_value' => '500', 'strength_unit' => 'MG', 'strength_denominator_unit' => 'TABLET', 'dose_calculation_enabled' => true]);
        $unit = DB::table('satuans')->insertGetId(['kode' => 'tablet']);
        DB::table('item_units')->insert(['id_item' => 'A', 'satuan_id' => $unit, 'factor_to_base' => 1]);
        $this->postJson(route('dokter.ui.eresep.racikan.store', $this->prescription), [
            'nama_racikan' => 'New', 'qty_hasil' => 1,
            'ingredients' => [['id_item' => 'A', 'dose_value' => '250', 'dose_unit' => 'MG']],
            'draft' => ['ordinary_items_submitted' => 1, 'draft_revision' => app(EResepService::class)->draftRevision($this->prescription), 'items' => $rows],
        ])->assertOk();
        $this->assertSame(array_column($rows, 'id'), array_keys($this->rows()));
        $this->assertSame([1, 8], array_column($this->rows(), 'qty'));
        $this->assertDatabaseHas('e_resep_racikan_ingredients', ['qty' => 0.5, 'dose_value' => 250, 'dose_unit' => 'MG', 'satuan_snapshot' => 'TABLET']);
    }

    public function test_stale_revision_rejects_without_replacing_or_deleting_saved_rows(): void
    {
        $this->save([['id_item' => 'A', 'qty' => 1], ['id_item' => 'B', 'qty' => 2]])->assertSessionHasNoErrors();
        $stale = app(EResepService::class)->draftRevision($this->prescription);
        $rows = array_values($this->rows());
        $rows[1]['qty'] = 4;
        $this->save($rows)->assertSessionHasNoErrors();
        $before = $this->state();
        $this->save([$rows[0]], ['draft_revision' => $stale])->assertSessionHasErrors('eresep');
        $this->assertSame($before, $this->state());
    }

    public static function immutableStates(): array
    {
        return [['prescription'], ['rme']];
    }

    #[DataProvider('immutableStates')]
    public function test_final_prescription_and_final_rme_remain_immutable(string $kind): void
    {
        $this->save([['id_item' => 'A', 'qty' => 1], ['id_item' => 'B', 'qty' => 2]])->assertSessionHasNoErrors();
        if ($kind === 'prescription') {
            $this->prescription->forceFill(['status_eresep' => 'final'])->save();
        } else {
            $this->prescription->rme->update(['status_rme' => Rme::STATUS_FINAL]);
        }
        $before = $this->state();
        $this->save([array_merge(array_values($this->rows())[0], ['qty' => 99])])->assertSessionHasErrors('eresep');
        $this->assertSame($before, $this->state());
        $this->get(route('dokter.ui.eresep.show', $this->prescription))->assertOk()->assertDontSee('data-cancel-racikan-changes', false);
    }

    public function test_only_editable_existing_racikans_have_non_submit_cancel_controls(): void
    {
        foreach (['A', 'B'] as $name) {
            EResepRacikan::create(['id_racikan' => 'RCK'.$name, 'id_eresep' => $this->prescription->id_eresep, 'nama_racikan' => 'Racikan '.$name, 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'bungkus']);
        }
        $before = $this->state();
        $page = $this->get(route('dokter.ui.eresep.show', $this->prescription))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($page->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(2, $xpath->query('//form[@data-racikan-id]//button[@data-cancel-racikan-changes and @type="button"]')->length);
        $this->assertSame(0, $xpath->query('//form[not(@data-racikan-id)]//button[@data-cancel-racikan-changes]')->length);
        $this->assertSame($before, $this->state());
    }

    public function test_browser_cancel_restores_only_its_own_rows_and_clinical_handlers_without_mutation(): void
    {
        $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
        if (! is_executable($chrome)) {
            $this->markTestSkipped('Local Chrome is unavailable.');
        }
        $this->save([['id_item' => 'A', 'qty' => 1], ['id_item' => 'B', 'qty' => 2]])->assertSessionHasNoErrors();
        foreach (['A', 'B'] as $name) {
            EResepRacikan::create(['id_racikan' => 'RCK'.$name, 'id_eresep' => $this->prescription->id_eresep, 'nama_racikan' => 'Racikan '.$name, 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
            foreach (['A', 'B'] as $i => $medicine) {
                DB::table('e_resep_racikan_ingredients')->insert([
                    'id_racikan' => 'RCK'.$name, 'id_item' => $medicine, 'nama_item_snapshot' => 'Medicine '.$medicine,
                    'qty' => $i + 1, 'satuan_snapshot' => 'tablet', 'urutan' => $i + 1,
                ]);
            }
        }
        $before = $this->state();
        $html = $this->get(route('dokter.ui.eresep.show', $this->prescription))->assertOk()->getContent();
        // Keep the real rendered forms and inline coordinator; avoid external assets/services.
        $html = preg_replace('/<script\b[^>]*\bsrc=[^>]*>[\s\S]*?<\/script>/i', '', $html);
        $html = preg_replace('/<(?:link|img)\b[^>]*>/i', '', $html);
        $clinical = '<script data-item-search-url="/fixture-search">'.file_get_contents(public_path('js/racikan-clinical-entry.js')).'</script>';
        $probe = <<<'JS'
<script>
(async () => {
    const checks = [];
    const check = (name, condition) => { if (!condition) throw Error(name); checks.push(name); };
    const result = document.createElement('pre'); result.id = 'browser-result'; document.body.appendChild(result);
    const requests = [];
    window.fetch = async (url, options) => {
        requests.push({url, entries: Array.from(options.body.entries())});
        return {ok: false, json: async () => ({message: 'Fixture response: no server mutation'})};
    };
    const tick = () => new Promise(resolve => setTimeout(resolve, 0));
    try {
        const a = document.querySelector('[data-racikan-id="RCKA"]');
        const b = document.querySelector('[data-racikan-id="RCKB"]');
        const ordinary = document.getElementById('eresep-form');
        const values = form => JSON.stringify(Array.from(new FormData(form).entries()));
        const originalA = values(a); const originalB = values(b);
        a.querySelector('[name="nama_racikan"]').value = 'Edited A';
        b.querySelector('[name="nama_racikan"]').value = 'Edited B';
        const editedB = values(b);
        a.requestSubmit(); await tick();
        check('A blocked with B identified', requests.length === 0 && document.getElementById('draft-action-error').textContent.includes('Racikan B'));
        b.requestSubmit(); await tick();
        check('B blocked with A identified', requests.length === 0 && document.getElementById('draft-action-error').textContent.includes('Racikan A'));
        ordinary.requestSubmit(); await tick();
        check('ordinary save cannot discard dirty racikans', requests.length === 0 && b.querySelector('[name="nama_racikan"]').value === 'Edited B');
        a.querySelector('[data-remove-ingredient]').click();
        a.querySelector('[data-add-ingredient]').click();
        check('fixture changed ingredient identities', values(a) !== originalA);
        a.querySelector('[data-cancel-racikan-changes]').click();
        check('cancel restores all A fields and removed rows', values(a) === originalA);
        check('B retains every unsaved value', values(b) === editedB);
        check('cancel sends no request and keeps both forms', requests.length === 0 && document.querySelectorAll('[data-racikan-id]').length === 2);
        a.querySelector('[data-add-ingredient]').click();
        check('restored add handler works', a.querySelectorAll('[data-ingredient-row]').length === 3);
        a.querySelector('[data-cancel-racikan-changes]').click();
        a.querySelector('[data-remove-ingredient]').click();
        check('restored remove handler works', a.querySelectorAll('[data-ingredient-row]').length === 1);
        a.querySelector('[data-cancel-racikan-changes]').click();
        check('repeated cancel remains clean', values(a) === originalA && values(b) === editedB);
        b.requestSubmit(); await tick();
        check('B can save after cancelling A', requests.length === 1 && requests[0].entries.some(([key, value]) => key === 'nama_racikan' && value === 'Edited B'));
        check('failed request preserves B without reload', values(b) === editedB);
        b.querySelector('[data-cancel-racikan-changes]').click();
        check('B cancel restores only its own persisted baseline', values(b) === originalB && values(a) === originalA && requests.length === 1);
        result.textContent = JSON.stringify({ok: true, checks});
    } catch (error) { result.textContent = JSON.stringify({ok: false, error: error.stack, checks}); }
})();
</script>
JS;
        $html = str_replace('</body>', $clinical.$probe.'</body>', $html);
        $directory = sys_get_temp_dir().'/kamarifarma-eresep-browser-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            file_put_contents($directory.'/fixture.html', $html);
            $process = new \Symfony\Component\Process\Process([
                $chrome, '--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--no-default-browser-check',
                '--user-data-dir='.$directory.'/profile', '--virtual-time-budget=4000', '--dump-dom', 'file://'.$directory.'/fixture.html',
            ]);
            $process->setTimeout(30);
            $process->mustRun();
            $dom = new \DOMDocument;
            @$dom->loadHTML($process->getOutput());
            $node = (new \DOMXPath($dom))->query('//pre[@id="browser-result"]')->item(0);
            $this->assertNotNull($node, 'Chrome did not produce a browser result.');
            $result = json_decode($node->textContent, true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($result['ok'], json_encode($result));
            $this->assertCount(13, $result['checks']);
            $this->assertSame($before, $this->state());
        } finally {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($directory);
        }
    }

    private function save(array $items, array $header = []): \Illuminate\Testing\TestResponse
    {
        return $this->put(route('dokter.ui.eresep.update', $this->prescription), array_merge([
            'ordinary_items_submitted' => 1, 'draft_revision' => app(EResepService::class)->draftRevision($this->prescription), 'items' => $items,
        ], $header));
    }

    private function rows(): array
    {
        return $this->prescription->items()->orderBy('id')->get()->keyBy('id')->map(fn ($row) => $row->only([
            'id', 'id_item', 'nama_item_snapshot', 'satuan_snapshot', 'qty', 'dosis', 'aturan_pakai', 'catatan_item',
        ]))->all();
    }

    private function foreignRow(): EResepItem
    {
        $rme = Rme::create(['id_rme' => 'OTHER', 'id_pasien' => 'P', 'id_dokter' => 'D1', 'tgl_kunjungan' => '2026-10-30', 'status_rme' => Rme::STATUS_CLAIMED]);
        $other = app(EResepService::class)->createFromFinalRme($rme, $this->doctor);

        return EResepItem::create(['id_eresep' => $other->id_eresep, 'id_item' => 'D', 'qty' => 4]);
    }

    private function state(): string
    {
        return json_encode([
            DB::table('e_reseps')->orderBy('id_eresep')->get(), DB::table('e_resep_items')->orderBy('id')->get(),
            DB::table('e_resep_racikans')->orderBy('id_racikan')->get(), DB::table('e_resep_racikan_ingredients')->orderBy('id')->get(),
        ], JSON_THROW_ON_ERROR);
    }
}
