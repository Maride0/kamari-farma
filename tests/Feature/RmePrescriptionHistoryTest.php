<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Rme;
use App\Models\User;
use App\Services\RmeMedicalHistoryService;
use App\View\RmePrescriptionSnapshot;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RmeHistorySchema;
use Tests\TestCase;

class RmePrescriptionHistoryTest extends TestCase
{
    private Rme $current;

    protected function setUp(): void
    {
        parent::setUp();
        RmeHistorySchema::create();
        $user = User::factory()->create(['role' => 'dokter', 'status' => 'active', 'email_verified_at' => now()]);
        Dokter::create(['id_dokter' => 'D', 'user_id' => $user->id]);
        DB::table('pasiens')->insert([
            ['id_pasien' => 'P', 'nama_pasien' => 'Patient fixture', 'no_rm' => 'RM-P'],
            ['id_pasien' => 'OTHER', 'nama_pasien' => 'Other patient', 'no_rm' => 'RM-OTHER'],
        ]);
        DB::table('items')->insert(['id_item' => 'MED', 'nama_item' => 'Current master name', 'tipe_item' => 'obat', 'satuan' => 'dus', 'is_active' => false]);
        $this->current = $this->visit('CURRENT', date: '2026-10-31', status: 'claimed');
        $this->actingAs($user);
    }

    public static function prescriptionEligibility(): array
    {
        return [
            'final matching' => ['final', 'P', 'PAST', 'internal', true],
            'draft prescription' => ['draft', 'P', 'PAST', 'internal', false],
            'explicit mismatch' => ['final', 'OTHER', 'PAST', 'internal', false],
            'legacy null patient' => ['final', null, 'PAST', 'internal', true],
            'external without RME' => ['final', 'P', null, 'external', false],
            'current prescription' => ['final', 'P', 'CURRENT', 'internal', false],
        ];
    }

    #[DataProvider('prescriptionEligibility')]
    public function test_only_verified_final_prescriptions_are_included(string $status, ?string $patient, ?string $rme, string $source, bool $included): void
    {
        $this->visit('PAST');
        $this->prescription('RX', $rme, $patient, $status, $source);
        $this->medicine('RX', 'Saved medicine');
        $before = $this->state();
        $record = $this->history()->sole();
        $this->assertSame($included, RmePrescriptionSnapshot::forRecord($record) !== null);
        $html = $this->render($record);
        $this->assertSame($included, str_contains($html, 'Saved medicine'));
        $this->assertSame(! $included, str_contains($html, 'Tidak ada e-Resep final pada kunjungan ini.'));
        $this->assertSame($before, $this->state());
    }

    public function test_history_scope_dates_final_status_and_cross_doctor_behavior_are_preserved(): void
    {
        $other = User::factory()->create(['role' => 'dokter']);
        Dokter::create(['id_dokter' => 'D2', 'user_id' => $other->id]);
        foreach ([['OLD', 'P', 'final', '2026-10-28', 'D2'], ['RECENT', 'P', 'final', '2026-10-30', 'D'],
            ['OTHER-PATIENT', 'OTHER', 'final', '2026-10-29', 'D'], ['FUTURE', 'P', 'final', '2026-11-01', 'D'],
            ['DRAFT', 'P', 'draft', '2026-10-29', 'D'], ['CLAIMED', 'P', 'claimed', '2026-10-29', 'D']] as [$id, $patient, $status, $date, $doctor]) {
            $this->visit($id, $patient, $date, $status, $doctor);
            $this->prescription('RX-'.$id, $id, $patient);
            $this->medicine('RX-'.$id, 'Medicine '.$id);
        }
        $history = $this->history();
        $this->assertSame(['RECENT', 'OLD'], $history->modelKeys());
        $this->assertSame('Medicine OLD', RmePrescriptionSnapshot::forRecord($history->last())['items'][0]['name']);
        $this->get(route('dokter.ui.rme.show', $this->current))->assertOk()->assertSee('Medicine OLD')->assertDontSee('Medicine OTHER-PATIENT');
    }

    public function test_prescribed_names_units_dose_usage_and_multiple_rows_do_not_follow_master_changes(): void
    {
        $this->visit('PAST');
        $this->prescription('RX', 'PAST');
        $this->medicine('RX', 'Original name B', id: 20);
        $this->medicine('RX', 'Original name A', id: 10);
        DB::table('items')->update(['nama_item' => 'Renamed master', 'satuan' => 'kemasan', 'is_active' => false]);
        $before = $this->state();
        $record = $this->history()->sole();
        $snapshot = RmePrescriptionSnapshot::forRecord($record);
        $this->assertSame([10, 20], array_column($snapshot['items'], 'id'));
        $this->assertSame('7', $snapshot['items'][0]['quantity']);
        $this->assertSame('tablet', $snapshot['items'][0]['unit']);
        $this->assertSame('500 mg/tablet', $snapshot['items'][0]['dose']);
        $html = $this->render($record);
        foreach (['Original name A', 'Original name B', '7 tablet', '500 mg/tablet', 'Sesudah makan', 'Catatan klinis'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Renamed master', $html);
        $this->assertStringNotContainsString('kemasan', $html);
        $this->assertSame($before, $this->state());
    }

    public function test_multiple_racikans_structured_and_legacy_ingredients_keep_exact_clinical_values(): void
    {
        $this->visit('PAST');
        $this->prescription('RX', 'PAST');
        $this->racikan('B', 'RX', 2);
        $this->racikan('A', 'RX', 1);
        $this->ingredient('A', 'Second ingredient', 2, true);
        $this->ingredient('A', 'First ingredient', 1, false);
        DB::table('e_resep_racikan_ingredients')->whereNotNull('dose_value')->update(['dosis' => 'Instruksi bahan tersimpan']);
        $before = $this->state();
        $record = $this->history()->sole();
        $snapshot = RmePrescriptionSnapshot::forRecord($record);
        $this->assertSame(['A', 'B'], array_column($snapshot['racikans'], 'id'));
        $this->assertSame('9,125', $snapshot['racikans'][0]['quantity']);
        $ingredients = $snapshot['racikans'][0]['ingredients'];
        $this->assertSame(['First ingredient', 'Second ingredient'], array_column($ingredients, 'name'));
        $this->assertSame('0,125012345678', $ingredients[0]['quantity']);
        $this->assertSame('0,000000000001', $ingredients[1]['quantity']);
        $this->assertSame('0,000001 MG', $ingredients[1]['dose']);
        $this->assertSame('100 MG/tablet', $ingredients[1]['strength']);
        $html = $this->render($record);
        foreach (['9,125 bungkus', 'Komposisi per bungkus', '0,125012345678 tablet per bungkus',
            'Dosis: 0,000001 MG per bungkus', 'Setara tersimpan: 0,000000000001 tablet per bungkus', 'Kekuatan tersimpan: 100 MG/tablet'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('Catatan bahan: Instruksi bahan tersimpan', $html);
        $this->assertSame($before, $this->state());
    }

    public function test_missing_and_partial_legacy_fields_are_neutral_and_never_filled_from_item_master(): void
    {
        $this->visit('PAST');
        $this->prescription('RX', 'PAST');
        $this->medicine('RX', null);
        DB::table('e_resep_items')->update(['satuan_snapshot' => null, 'dosis' => null, 'aturan_pakai' => null]);
        $this->racikan('A', 'RX');
        $this->ingredient('A', 'Partial ingredient', 1, false);
        DB::table('e_resep_racikan_ingredients')->update(['nama_item_snapshot' => null, 'satuan_snapshot' => null, 'dose_value' => '5.000000']);
        $html = $this->render($this->history()->sole());
        $this->assertStringContainsString('Tidak tercatat', $html);
        $this->assertStringContainsString('Dosis: -', $html);
        $this->assertStringContainsString('Aturan pakai: -', $html);
        $this->assertStringNotContainsString('Current master name', $html);
        $this->assertStringNotContainsString('Kekuatan tersimpan', $html);
    }

    public function test_snapshot_markup_is_escaped_read_only_and_has_no_billing_or_mutation_controls(): void
    {
        $this->visit('PAST');
        $this->prescription('RX', 'PAST');
        $this->medicine('RX', '<script>unsafe()</script>');
        $this->racikan('A', 'RX');
        $this->ingredient('A', 'Ingredient', 1, true);
        $before = $this->state();
        $html = $this->render($this->history()->sole());
        $this->assertStringContainsString('&lt;script&gt;unsafe()&lt;/script&gt;', $html);
        foreach (['<script>', '<form', '<input', '<button', '<a ', '<textarea', '<select', 'harga', 'Rp ', 'POS', 'finalize', 'delete'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html);
        }
        $this->assertSame($before, $this->state());
    }

    public function test_presenter_rejects_a_wrong_rme_link_even_if_given_an_already_loaded_relation(): void
    {
        $past = $this->visit('PAST');
        $this->prescription('RX', 'CURRENT');
        $prescription = \App\Models\EResep::first();
        $past->setRelation('eResep', $prescription);
        $this->assertNull(RmePrescriptionSnapshot::forRecord($past));
        $this->assertNull(RmePrescriptionSnapshot::forRecord($this->current->setRelation('eResep', $prescription)));
    }

    public function test_no_prescription_and_final_prescription_without_details_have_safe_empty_states(): void
    {
        $this->visit('PAST');
        $this->assertStringContainsString('Tidak ada e-Resep final pada kunjungan ini.', $this->render($this->history()->sole()));
        $this->prescription('RX', 'PAST');
        $this->assertStringContainsString('Rincian obat tidak tercatat.', $this->render($this->history()->sole()));
    }

    public function test_doctor_authorization_is_unchanged_for_active_and_final_rmes(): void
    {
        $user = User::factory()->create(['role' => 'dokter', 'status' => 'active', 'email_verified_at' => now()]);
        Dokter::create(['id_dokter' => 'OTHER-DOCTOR', 'user_id' => $user->id]);
        $past = $this->visit('PAST');
        $this->prescription('RX', 'PAST');
        $this->medicine('RX', 'Shared final history');
        $this->actingAs($user)->get(route('dokter.ui.rme.show', $this->current))->assertForbidden();
        $this->actingAs($user)->get(route('dokter.ui.rme.show', $past))->assertOk();
        $withoutProfile = User::factory()->create(['role' => 'dokter', 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($withoutProfile)->get(route('dokter.ui.rme.show', $past))->assertForbidden();
        $cashier = User::factory()->create(['role' => 'kasir', 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($cashier)->get(route('dokter.ui.rme.show', $past))->assertForbidden();
    }

    public function test_history_query_count_is_bounded_and_large_histories_are_not_truncated(): void
    {
        $this->visit('PAST');
        $this->prescription('RX', 'PAST');
        $this->medicine('RX', 'Medicine');
        $this->racikan('A', 'RX');
        $this->ingredient('A', 'Ingredient', 1, true);
        DB::enableQueryLog();
        $this->history();
        $baseline = count(DB::getQueryLog());
        DB::disableQueryLog();
        foreach (range(1, 65) as $index) {
            $this->visit('PAST-'.$index);
            $this->prescription('RX-'.$index, 'PAST-'.$index);
            $this->medicine('RX-'.$index, 'Medicine '.$index);
            $this->racikan('R-'.$index, 'RX-'.$index);
            $this->ingredient('R-'.$index, 'Ingredient '.$index, 1, false);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $history = $this->history();
        $this->assertCount(66, $history);
        $this->assertSame($baseline, count(DB::getQueryLog()));
        $this->assertLessThanOrEqual(8, $baseline);
        DB::flushQueryLog();
        foreach ($history as $record) {
            $this->render($record);
        }
        $this->assertSame([], DB::getQueryLog(), 'History cards must never issue a query.');
        DB::disableQueryLog();
    }

    public function test_browser_disclosures_are_read_only_and_fit_mobile_and_desktop(): void
    {
        $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
        $manifestPath = public_path('build/manifest.json');
        if (! is_executable($chrome) || ! is_file($manifestPath)) {
            $this->markTestSkipped('Chrome and compiled application CSS are required.');
        }
        $this->visit('PAST');
        $this->prescription('RX', 'PAST');
        $this->medicine('RX', 'Historical medicine');
        $this->racikan('A', 'RX');
        $this->ingredient('A', 'Historical ingredient', 1, true);
        $before = $this->state();
        $html = $this->get(route('dokter.ui.rme.show', $this->current))->assertOk()->getContent();
        $html = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $html);
        $html = preg_replace('/<(?:link|img)\b[^>]*>/i', '', $html);
        $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $html = str_replace('</head>', '<style>'.$css.'</style></head>', $html);
        $probe = <<<'JS'
<script>
(async()=>{
    const output=document.createElement('pre');output.id='revenue-browser-result';document.body.appendChild(output);
    const checks=[];const check=(name,ok)=>{if(!ok)throw Error(name);checks.push(name);};
    try{
        const card=document.querySelector('[data-rme-history-entry="PAST"]');
        check('history starts collapsed',!card.open);
        card.querySelector('summary').click();check('history opens',card.open);
        const root=card.querySelector('[data-rme-prescription-history]');
        check('summary title retained',root.textContent.includes('e-Resep Kunjungan Ini'));
        check('ordinary prescription visible',root.textContent.includes('Historical medicine')&&root.textContent.includes('7 tablet'));
        const composition=[...root.querySelectorAll('details')].find(node=>node.querySelector('summary').textContent.includes('Komposisi'));
        check('composition starts collapsed',!composition.open);
        composition.querySelector('summary').click();check('composition opens',composition.open);
        check('clinical values retained',composition.textContent.includes('0,000000000001 tablet per bungkus'));
        check('no mutation controls or editor links',root.querySelectorAll('form,input,button,a,textarea,select').length===0);
        check('no billing labels',!/(?:Rp\s|Harga|POS|Pembayaran)/.test(root.textContent));
        await new Promise(resolve=>setTimeout(resolve,0));
        check('summary fits viewport',root.getBoundingClientRect().left>=0&&root.getBoundingClientRect().right<=innerWidth+1);
        check('summary has no horizontal overflow',root.scrollWidth<=root.clientWidth+1);
        output.textContent=JSON.stringify({ok:true,checks,width:innerWidth});
    }catch(error){output.textContent=JSON.stringify({ok:false,error:error.stack,checks,width:innerWidth});}
})();
</script>
JS;
        $html = str_replace('</body>', $probe.'</body>', $html);
        $directory = sys_get_temp_dir().'/kamarifarma-history-browser-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            file_put_contents($directory.'/fixture.html', $html);
            $process = new \Symfony\Component\Process\Process([$chrome, '--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--no-default-browser-check', '--user-data-dir='.$directory.'/profile', '--remote-debugging-port=0', 'about:blank']);
            $process->start();
            try {
                $portFile = $directory.'/profile/DevToolsActivePort';
                for ($attempt = 0; $attempt < 150 && ! is_file($portFile); $attempt++) {
                    usleep(20000);
                }
                $this->assertFileExists($portFile);
                $port = trim(file($portFile)[0]);
                // Reuse the existing local CDP fixture runner; no application server or requests.
                foreach ([390, 1280] as $width) {
                    $probeProcess = new \Symfony\Component\Process\Process(['node', base_path('tests/Browser/revenue-dashboard.mjs'), $port, $directory.'/fixture.html', (string) $width]);
                    $probeProcess->setTimeout(20);
                    $probeProcess->mustRun();
                    $result = json_decode($probeProcess->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                    $this->assertTrue($result['ok'], json_encode($result));
                    $this->assertSame($width, $result['width']);
                    $this->assertCount(11, $result['checks']);
                }
            } finally {
                $process->stop();
            }
        } finally {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($directory);
        }
        $this->assertSame($before, $this->state());
    }

    private function visit(string $id, string $patient = 'P', string $date = '2026-10-25', string $status = 'final', string $doctor = 'D'): Rme
    {
        return Rme::create(['id_rme' => $id, 'id_pasien' => $patient, 'id_dokter' => $doctor, 'tgl_kunjungan' => $date, 'status_rme' => $status,
            'keluhan' => 'Subjective preserved', 'pemeriksaan' => 'Objective preserved', 'diagnosis_text' => 'Diagnosis preserved']);
    }

    private function prescription(string $id, ?string $rme, ?string $patient = 'P', string $status = 'final', string $source = 'internal'): void
    {
        DB::table('e_reseps')->insert(['id_eresep' => $id, 'id_rme' => $rme, 'id_pasien' => $patient, 'status_eresep' => $status, 'source' => $source]);
    }

    private function medicine(string $prescription, ?string $name, ?int $id = null): void
    {
        $row = ['id_eresep' => $prescription, 'id_item' => 'MED', 'nama_item_snapshot' => $name,
            'satuan_snapshot' => 'tablet', 'qty' => 7, 'dosis' => '500 mg', 'aturan_pakai' => 'Sesudah makan', 'catatan_item' => 'Catatan klinis'];
        if ($id !== null) {
            $row['id'] = $id;
        }
        DB::table('e_resep_items')->insert($row);
    }

    private function racikan(string $id, string $prescription, int $order = 1): void
    {
        DB::table('e_resep_racikans')->insert(['id_racikan' => $id, 'id_eresep' => $prescription, 'nama_racikan' => 'Racikan '.$id,
            'qty_hasil' => '9.125', 'satuan_hasil_snapshot' => 'bungkus', 'aturan_pakai' => 'Dua kali sehari', 'urutan' => $order]);
    }

    private function ingredient(string $group, string $name, int $order, bool $structured): void
    {
        DB::table('e_resep_racikan_ingredients')->insert(['id_racikan' => $group, 'id_item' => 'MED', 'nama_item_snapshot' => $name,
            'satuan_snapshot' => 'tablet', 'qty' => $structured ? '0.000000000001' : '0.125012345678', 'urutan' => $order,
            'dose_value' => $structured ? '0.000001' : null, 'dose_unit' => $structured ? 'MG' : null,
            'strength_value_snapshot' => $structured ? '100.000000' : null, 'strength_unit_snapshot' => $structured ? 'MG' : null,
            'strength_denominator_snapshot' => $structured ? 'tablet' : null]);
    }

    private function history(): \Illuminate\Database\Eloquent\Collection
    {
        return app(RmeMedicalHistoryService::class)->previousFinalRecords($this->current);
    }

    private function render(Rme $record): string
    {
        return view('dokter.ui.partials.rme-prescription-history', ['history' => $record])->render();
    }

    private function state(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get()->all(),
            ['rmes', 'e_reseps', 'e_resep_items', 'e_resep_racikans', 'e_resep_racikan_ingredients']), JSON_THROW_ON_ERROR);
    }
}
