<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\JurnalEntry;
use App\Models\Setting;
use App\Models\User;
use App\Services\GeneralLedgerPdfLayout;
use Database\Seeders\CoaHeaderSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RacikanPosMasterSeeder;
use Database\Seeders\SettingSeeder;
use Dompdf\Canvas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinalAccountingPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CoaHeaderSeeder::class, CoaSeeder::class, RacikanPosMasterSeeder::class, SettingSeeder::class]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
    }

    public function test_accounting_settings_page_and_navigation_are_not_user_facing(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.settings.akuntansi'));
        $this->get('/admin/settings/akuntansi')->assertNotFound();

        foreach (['admin.settings.umum', 'admin.settings.qris', 'admin.settings.fee-dokter'] as $route) {
            $this->get(route($route))->assertOk()->assertDontSee('Akuntansi');
        }
    }

    public function test_accounting_mappings_cannot_be_changed_through_generic_settings_update(): void
    {
        $before = Setting::orderBy('key')->get()->toJson();
        $payload = ['section' => 'akuntansi', 'coa_kas_code' => '111', 'coa_bank_code' => '112', 'coa_qris_settlement_code' => '113',
            'coa_mdr_qris_code' => '521', 'coa_penjualan_obat_code' => '411', 'coa_pendapatan_jasa_dokter_code' => '412', 'coa_utang_jasa_dokter_code' => '212'];
        $this->post(route('admin.settings.update'), $payload)->assertSessionHasErrors('section');
        $this->assertSame($before, Setting::orderBy('key')->get()->toJson());
    }

    public function test_coa_filters_are_simple_header_labels_are_names_and_backend_capabilities_remain(): void
    {
        foreach (['admin', 'kasir'] as $prefix) {
            $response = $this->get(route($prefix.'.coa.index', ['q' => 'Pendapatan', 'tipe' => 'pendapatan', 'header_id' => CoaHeader::where('code', '42')->value('id')]))->assertOk();
            $xpath = new \DOMXPath($this->dom($response->getContent()));
            $this->assertSame(0, $xpath->query('//form[@method="GET"]//*[@name="kode_akun" or @name="sort"]')->length);
            foreach (['q', 'tipe', 'header_id', 'status'] as $name) {
                $this->assertSame(1, $xpath->query('//form[@method="GET"]//*[@name="'.$name.'"]')->length);
            }
            foreach (CoaHeader::orderBy('code')->get() as $header) {
                $option = $xpath->query('//select[@name="header_id"]/option[@value="'.$header->id.'"]')->item(0);
                $this->assertSame($header->name, trim($option->textContent));
            }
            $this->assertSame(['412', '413', '415', '418'], $response->viewData('coas')->modelKeys());
            $this->get(route($prefix.'.coa.index', ['kode_akun' => '41', 'sort' => 'code_desc']))->assertViewHas('coas',
                fn ($coas) => $coas->modelKeys() === ['418', '417', '416', '415', '414', '413', '412', '411']);
            $edit = $this->get(route($prefix.'.coa.edit', '412'))->assertOk();
            $xpath = new \DOMXPath($this->dom($edit->getContent()));
            foreach ($xpath->query('//select[@name="header_id"]/option[@value!=""]') as $option) {
                $this->assertSame(CoaHeader::findOrFail($option->getAttribute('value'))->name, trim($option->textContent));
            }
        }
    }

    public function test_reporting_selectors_keep_appropriate_active_historical_accounts_and_print_all_is_pdf_only(): void
    {
        Coa::findOrFail('511')->update(['status' => 'nonaktif']);
        foreach (['admin.laporan.jurnal-umum', 'admin.laporan.buku-besar'] as $route) {
            $response = $this->get(route($route))->assertOk();
            $xpath = new \DOMXPath($this->dom($response->getContent()));
            foreach (['414', '521'] as $code) {
                $this->assertGreaterThan(0, $xpath->query('//select[@name="kode_akun"]/option[@value="'.$code.'"]')->length);
            }
            $this->assertSame(0, $xpath->query('//select[@name="kode_akun"]/option[@value="213"]')->length);
            $this->assertSame(0, $xpath->query('//select[@name="kode_akun"]/option[@value="511"]')->length);
            if ($route === 'admin.laporan.buku-besar') {
                $this->assertSame(0, $xpath->query('//form[not(@target)]//option[@value="all"]')->length);
                $this->assertSame(1, $xpath->query('//form[@target="_blank"]//option[@value="all"]')->length);
            }
        }
        $this->get(route('admin.laporan.jasa-dokter'))->assertOk()->assertSee('value="cash"', false)->assertSee('value="bank"', false);
    }

    public function test_all_account_pdf_reuses_individual_balances_filters_and_includes_inactive_history_only_when_it_moves(): void
    {
        Coa::findOrFail('511')->update(['status' => 'nonaktif']);
        foreach ([['111', 'D', 100], ['111', 'K', 30], ['212', 'K', 200], ['212', 'D', 40], ['414', 'D', 15], ['414', 'K', 5], ['511', 'D', 50]] as $i => [$code, $side, $amount]) {
            JurnalEntry::create(['tgl_jurnal' => '2026-10-20', 'ref_type' => 'adjustment', 'ref_id' => 'MATCH-'.$i,
                'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'keterangan' => 'MATCH entry '.$i]);
        }
        foreach ([['111', '2026-09-30', 'MATCH prior'], ['112', '2026-10-20', 'OTHER search'], ['113', '2026-11-01', 'MATCH future']] as [$code, $date, $label]) {
            JurnalEntry::create(['tgl_jurnal' => $date, 'ref_type' => 'adjustment', 'ref_id' => $label,
                'kode_akun' => $code, 'posisi_dr_cr' => 'D', 'nominal' => 900, 'keterangan' => $label]);
        }
        $before = JurnalEntry::orderBy('id')->get()->toJson();
        $filters = ['from' => '2026-10-01', 'to' => '2026-10-31', 'q' => 'MATCH'];
        $individual = [];
        foreach (['111', '212', '414', '511'] as $code) {
            $data = app(\App\Http\Controllers\Admin\LaporanAkuntansiController::class)->bukuBesar(
                \Illuminate\Http\Request::create('/', 'GET', $filters + ['kode_akun' => $code]))->getData();
            $individual[$code] = [$data['entries']->modelKeys(), $data['runningBalances'], $data['normalBalance']];
        }
        $captured = null;
        $layout = new GeneralLedgerPdfLayout;
        $this->mock(GeneralLedgerPdfLayout::class)->shouldReceive('render')->once()->andReturnUsing(function ($document) use (&$captured, $layout) {
            $captured = $document;

            return $layout->render($document);
        });
        $response = $this->get(route('admin.laporan.buku-besar.cetak', $filters + ['kode_akun' => 'all']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertSame(['111', '212', '414', '511'], array_map(fn ($section) => $section['selectedCoa']->kode_akun, $captured['sections']));
        foreach ($captured['sections'] as $section) {
            $code = $section['selectedCoa']->kode_akun;
            $this->assertSame($individual[$code], [$section['entries']->modelKeys(), $section['runningBalances'], $section['normalBalance']]);
            $this->assertSame(['111' => 70, '212' => 160, '414' => 10, '511' => 50][$code], end($section['runningBalances']));
        }
        $this->assertSame($before, JurnalEntry::orderBy('id')->get()->toJson());
    }

    public function test_all_account_pdf_validates_period_and_is_admin_only(): void
    {
        foreach ([[], ['from' => '2026-10-31', 'to' => '2026-10-01']] as $dates) {
            $this->getJson(route('admin.laporan.buku-besar.cetak', ['kode_akun' => 'all'] + $dates))->assertUnprocessable();
        }
        $this->get(route('admin.laporan.buku-besar.cetak', ['kode_akun' => 'all', 'from' => '2026-10-01', 'to' => '2026-10-31']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        foreach (['kasir', 'dokter'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']))
                ->get(route('admin.laporan.buku-besar.cetak', ['kode_akun' => 'all', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertForbidden();
        }
    }

    public function test_all_account_pdf_repeats_each_section_identity_and_never_mixes_balances_on_continuation_pages(): void
    {
        $sections = [];
        foreach (['111' => ['D', 100], '212' => ['K', 200]] as $code => [$side, $amount]) {
            $entries = collect();
            $balances = [];
            for ($i = 1; $i <= 70; $i++) {
                $entry = new JurnalEntry(['tgl_jurnal' => '2026-10-20', 'kode_akun' => (string) $code, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'ref_id' => 'REF-'.$code.'-'.$i, 'keterangan' => 'ENTRY-'.$code.'-'.$i.' END']);
                $entry->id = $code * 100 + $i;
                $entries->push($entry);
                $balances[$entry->id] = $i * $amount;
            }
            $sections[] = ['selectedCoa' => Coa::findOrFail((string) $code), 'normalBalance' => $side, 'entries' => $entries,
                'runningBalances' => $balances, 'ledgerReferences' => []];
        }
        $pdf = app(GeneralLedgerPdfLayout::class)->render(['sections' => $sections, 'filters' => ['from' => '2026-10-01', 'to' => '2026-10-31']]);
        $footer = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pages = [];
        $pdf->setCallbacks([
            ['event' => 'end_document', 'f' => $footer],
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas) use (&$pages) {
                if ($frame->get_node() instanceof \DOMText && trim($frame->get_node()->nodeValue) !== '') {
                    $pages[$canvas->get_page_number()] = ($pages[$canvas->get_page_number()] ?? '').$frame->get_node()->nodeValue.' ';
                }
            }],
        ]);
        $pdf->render();
        $this->assertGreaterThanOrEqual(4, count($pages));
        foreach ($sections as $section) {
            $code = $section['selectedCoa']->kode_akun;
            for ($i = 1; $i <= 70; $i++) {
                $token = 'ENTRY-'.$code.'-'.$i.' END';
                $matches = array_filter($pages, fn ($text) => str_contains(preg_replace('/\s+/u', ' ', $text), $token));
                $this->assertCount(1, $matches);
                $text = reset($matches);
                $this->assertStringContainsString($section['selectedCoa']->nama_akun, $text);
                $this->assertStringContainsString('Saldo ('.$section['normalBalance'].')', $text);
                $this->assertStringContainsString('Rp '.number_format($i * $section['entries']->first()->nominal, 0, ',', '.'), $text);
            }
        }
        $this->assertStringNotContainsString('Rp -', implode(' ', $pages));
    }

    private function dom(string $html): \DOMDocument
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return $dom;
    }
}
