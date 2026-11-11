<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\JurnalEntry;
use App\Models\User;
use App\Services\GeneralLedgerPdfLayout;
use Dompdf\Canvas;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\JournalReportSchema;
use Tests\TestCase;

class AdminLedgerPdfTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        JournalReportSchema::create(false);
        Coa::create(['kode_akun' => '111', 'nama_akun' => 'Kas', 'tipe' => 'aset']);
        Coa::create(['kode_akun' => '411', 'nama_akun' => 'Pendapatan', 'tipe' => 'pendapatan']);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => null]));
    }

    public function test_admin_action_preserves_filters_and_drops_html_page_number(): void
    {
        $filters = ['kode_akun' => '111', 'from' => '2026-10-01', 'to' => '2026-10-31', 'q' => 'LEDGER', 'page' => 2];
        $html = $this->get(route('admin.laporan.buku-besar', $filters))->assertOk()->assertSee('Cetak PDF')->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $forms = (new \DOMXPath($dom))->query('//form[@target="_blank"]');
        $this->assertSame(1, $forms->length);
        $form = $forms->item(0);
        $this->assertSame(route('admin.laporan.buku-besar.cetak'), $form->getAttribute('action'));
        $this->assertSame(1, (new \DOMXPath($dom))->query('//*[@id="ledger-print-modal" and @role="dialog"]')->length);
        foreach (['from', 'to', 'q'] as $key) {
            $input = (new \DOMXPath($dom))->query('.//input[@name="'.$key.'"]', $form)->item(0);
            $this->assertSame($filters[$key], $input->getAttribute('value'));
        }
        $this->get(route('admin.laporan.buku-besar'))->assertOk()->assertSee('Cetak PDF');
    }

    public function test_pdf_requires_explicit_valid_period(): void
    {
        foreach ([[], ['from' => '2026-10-31', 'to' => '2026-10-01'], ['from' => 'bad', 'to' => '2026-10-01']] as $dates) {
            $this->getJson(route('admin.laporan.buku-besar.cetak', ['kode_akun' => '111'] + $dates))->assertUnprocessable();
        }
    }

    #[DataProvider('roles')]
    public function test_non_admin_roles_cannot_print(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']))
            ->get(route('admin.laporan.buku-besar.cetak', ['kode_akun' => '111']))->assertForbidden();
    }

    public static function roles(): array
    {
        return [['kasir'], ['dokter'], ['apoteker']];
    }

    public function test_auth_active_account_and_admin_middleware_are_preserved_without_cashier_route(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.laporan.buku-besar.cetak');
        foreach (['auth', 'verified', 'role:admin'] as $middleware) {
            $this->assertContains($middleware, $route->gatherMiddleware());
        }
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('kasir.laporan.buku-besar.cetak'));
        auth()->logout();
        $this->get($route->uri())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'inactive']))
            ->get(route('admin.laporan.buku-besar.cetak', ['kode_akun' => '111']))->assertRedirect(route('login'));
    }

    public function test_account_is_required_invalid_account_is_rejected_and_valid_empty_account_prints(): void
    {
        $this->from(route('admin.laporan.buku-besar'))->get(route('admin.laporan.buku-besar.cetak'))
            ->assertRedirect(route('admin.laporan.buku-besar'))->assertSessionHasErrors('kode_akun');
        $this->getJson(route('admin.laporan.buku-besar.cetak', ['kode_akun' => 'MISSING']))->assertUnprocessable()->assertJsonValidationErrors('kode_akun');
        $this->getJson(route('admin.laporan.buku-besar.cetak', ['kode_akun' => ['111']]))->assertUnprocessable();
        $response = $this->get(route('admin.laporan.buku-besar.cetak', ['kode_akun' => '111', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('buku-besar.pdf', $response->headers->get('Content-Disposition'));
    }

    #[DataProvider('accountNormals')]
    public function test_full_pdf_matches_all_filtered_html_pages_balances_and_existing_period_semantics(string $code, string $normal): void
    {
        for ($index = 1; $index <= 105; $index++) {
            JurnalEntry::create(['tgl_jurnal' => '2026-10-'.str_pad((string) (1 + $index % 3), 2, '0', STR_PAD_LEFT),
                'kode_akun' => $code, 'posisi_dr_cr' => $index % 3 ? 'D' : 'K', 'nominal' => 100,
                'ref_type' => 'adjustment', 'ref_id' => 'LEDGER-'.$index, 'keterangan' => 'LEDGER-'.$index.' END']);
        }
        foreach ([['2026-09-30', $code, 'LEDGER-BEFORE'], ['2026-11-01', $code, 'LEDGER-AFTER'],
            ['2026-10-01', $code, 'UNMATCHED'], ['2026-10-01', $code === '111' ? '411' : '111', 'LEDGER-WRONG-ACCOUNT']] as [$date, $account, $token]) {
            JurnalEntry::create(['tgl_jurnal' => $date, 'kode_akun' => $account, 'posisi_dr_cr' => 'D', 'nominal' => 9000,
                'ref_type' => 'adjustment', 'ref_id' => $token, 'keterangan' => $token]);
        }
        $filters = ['kode_akun' => $code, 'from' => '2026-10-01', 'to' => '2026-10-31', 'q' => 'LEDGER-'];
        $before = JurnalEntry::orderBy('id')->get()->toJson();
        $htmlIds = [];
        $htmlBalances = [];
        $htmlAmounts = [];
        for ($page = 1; $page <= 3; $page++) {
            $response = $this->get(route('admin.laporan.buku-besar', $filters + ['page' => $page]))->assertOk();
            $this->assertSame(50, $response->viewData('entries')->perPage());
            $htmlIds = array_merge($htmlIds, $response->viewData('entries')->pluck('id')->all());
            $htmlBalances += $response->viewData('runningBalances');
            foreach ($response->viewData('entries') as $entry) {
                $htmlAmounts[$entry->id] = [$entry->posisi_dr_cr, (int) $entry->nominal];
            }
        }
        $captured = null;
        $layout = new GeneralLedgerPdfLayout;
        $this->mock(GeneralLedgerPdfLayout::class)->shouldReceive('render')->once()->andReturnUsing(function ($document) use (&$captured, $layout) {
            $captured = $document;

            return $layout->render($document);
        });
        $response = $this->get(route('admin.laporan.buku-besar.cetak', $filters + ['page' => 2]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertCount(105, $captured['entries']);
        $this->assertSame($htmlIds, $captured['entries']->pluck('id')->all());
        $this->assertSame($htmlBalances, $captured['runningBalances']);
        $this->assertSame($normal, $captured['normalBalance']);
        $this->assertSame(JurnalEntry::where('kode_akun', $code)->whereBetween('tgl_jurnal', ['2026-10-01', '2026-10-31'])->where('keterangan', 'like', '%LEDGER-%')->orderBy('tgl_jurnal')->orderBy('id')->pluck('id')->all(), $htmlIds);
        $running = 0;
        foreach ($captured['entries'] as $entry) {
            $delta = ($entry->posisi_dr_cr === $normal ? 100 : -100);
            $running += $delta;
            $this->assertSame($running, $captured['runningBalances'][$entry->id]);
            $this->assertSame($code, $entry->kode_akun);
            $this->assertSame($htmlAmounts[$entry->id], [$entry->posisi_dr_cr, (int) $entry->nominal]);
        }
        $this->assertSame($before, JurnalEntry::orderBy('id')->get()->toJson());
    }

    public static function accountNormals(): array
    {
        return [['111', 'D'], ['411', 'K']];
    }

    public function test_layout_renders_multipage_rows_and_precomputed_balances_without_new_summary(): void
    {
        $document = self::document();
        $before = serialize($document);
        [$pdf, $pages] = $this->renderPages($document);
        $all = implode(' ', $pages);
        $this->assertGreaterThanOrEqual(3, count($pages));
        $this->assertStringStartsWith('%PDF-', $pdf->output());
        $this->assertSame(1, substr_count($all, 'APOTEK KAMARI FARMA'));
        $this->assertStringContainsString('APOTEK KAMARI FARMA', $pages[1]);
        $this->assertStringNotContainsString('Saldo Awal', $all);
        $this->assertStringNotContainsString('Saldo Akhir', $all);
        $position = -1;
        foreach ($document['entries'] as $entry) {
            $token = $entry->keterangan;
            $this->assertSame(1, substr_count($all, $token));
            $next = strpos($all, $token);
            $this->assertGreaterThan($position, $next);
            $position = $next;
            $page = $this->pageWith($pages, $token);
            foreach (['Tanggal', 'Referensi', 'Keterangan', 'Akun', 'Debit', 'Kredit', 'Saldo (D)',
                number_format($document['runningBalances'][$entry->id], 0, ',', '.')] as $text) {
                $this->assertStringContainsString($text, $pages[$page]);
            }
        }
        $this->assertSame($before, serialize($document));
        $pdf = app(GeneralLedgerPdfLayout::class)->render($document);
        $html = $pdf->getDomPDF()->getDom()->saveHTML();
        foreach (['table-header-group', 'table-row-group', 'page-break-inside: avoid', 'break-inside: avoid', '@page :first', '<thead>'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_long_description_and_reference_continue_without_losing_text_or_repeating_money(): void
    {
        $document = self::document(1);
        $label = str_repeat('Long description remains complete. ', 200).'LAST-LABEL';
        $reference = str_repeat('Long reference remains complete. ', 150).'LAST-REFERENCE';
        $document['ledgerReferences'][1] = ['label' => $label, 'reference' => $reference];
        [$pdf, $pages, $labels, $references] = $this->renderPages($document);
        $this->assertGreaterThanOrEqual(2, count($pages));
        $this->assertSame(preg_replace('/\s+/u', '', $label), preg_replace('/\s+/u', '', $labels));
        $this->assertSame(preg_replace('/\s+/u', '', $reference), preg_replace('/\s+/u', '', $references));
        $this->assertStringContainsString('LAST-LABEL', preg_replace('/\s+/u', '', implode(' ', $pages)));
        $this->assertStringContainsString('LAST-REFERENCE', preg_replace('/\s+/u', '', $references));
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_continuation_callback_identifies_account_period_and_page_only(): void
    {
        $pdf = app(GeneralLedgerPdfLayout::class)->render(self::document());
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $canvas = \Mockery::mock(Canvas::class);
        $canvas->shouldReceive('get_width')->andReturn(595.28);
        $canvas->shouldReceive('get_height')->andReturn(841.89);
        $drawn = [];
        $canvas->shouldReceive('text')->andReturnUsing(function (...$args) use (&$drawn) {
            $drawn[] = $args[2];
        });
        $metrics = $pdf->getDomPDF()->getFontMetrics();
        $callback(1, 3, $canvas, $metrics);
        $this->assertCount(2, $drawn);
        $this->assertStringStartsWith('Dicetak pada: ', $drawn[0]);
        $this->assertSame('Halaman 1 dari 3', $drawn[1]);
        $drawn = [];
        $callback(2, 3, $canvas, $metrics);
        $this->assertSame('BUKU BESAR', $drawn[0]);
        $this->assertSame('Akun: 111 — Kas', $drawn[1]);
        $this->assertSame('Periode: 01/10/2026 s/d 31/10/2026', $drawn[2]);
        $this->assertStringStartsWith('Dicetak pada: ', $drawn[3]);
        $this->assertSame('Halaman 2 dari 3', $drawn[4]);
    }

    private function renderPages(array $document): array
    {
        $pdf = app(GeneralLedgerPdfLayout::class)->render($document);
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pages = [];
        $labels = '';
        $references = '';
        $pdf->setCallbacks([
            ['event' => 'end_document', 'f' => $callback],
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas) use (&$pages, &$labels, &$references) {
                $node = $frame->get_node();
                if ($node instanceof \DOMText && trim($node->nodeValue) !== '') {
                    $page = $canvas->get_page_number();
                    $pages[$page] = ($pages[$page] ?? '').$node->nodeValue.' ';
                    if ($node->parentNode instanceof \DOMElement) {
                        if ($node->parentNode->getAttribute('class') === 'description') {
                            $labels .= $node->nodeValue;
                        }
                        if ($node->parentNode->getAttribute('class') === 'reference') {
                            $references .= $node->nodeValue;
                        }
                    }
                    $position = $frame->get_position();
                    $this->assertGreaterThanOrEqual(0, $position['y']);
                    $this->assertLessThanOrEqual($canvas->get_height() - 30, $position['y'] + $frame->get_margin_height());
                }
            }],
        ]);
        $pdf->render();

        return [$pdf, array_map(fn ($text) => preg_replace('/\s+/u', ' ', $text), $pages), $labels, $references];
    }

    private function pageWith(array $pages, string $token): int
    {
        foreach ($pages as $page => $text) {
            if (str_contains($text, $token)) {
                return $page;
            }
        }
        $this->fail('Missing ledger row '.$token);
    }

    /** Precomputed synthetic payload; never writes application data. */
    public static function document(int $count = 90): array
    {
        $entries = collect();
        $balances = [];
        $running = 0;
        for ($index = 1; $index <= $count; $index++) {
            $side = $index % 2 ? 'D' : 'K';
            $amount = $side === 'D' ? 100 : 25;
            $running += $side === 'D' ? $amount : -$amount;
            $entries->push((new JurnalEntry)->forceFill(['id' => $index, 'tgl_jurnal' => '2026-10-06', 'posisi_dr_cr' => $side,
                'nominal' => $amount, 'kode_akun' => '111', 'keterangan' => 'LEDGERROW-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT).' END']));
            $balances[$index] = $running;
        }

        return ['entries' => $entries, 'runningBalances' => $balances, 'ledgerReferences' => [], 'normalBalance' => 'D',
            'selectedCoa' => new Coa(['kode_akun' => '111', 'nama_akun' => 'Kas', 'tipe' => 'aset']),
            'filters' => ['from' => '2026-10-01', 'to' => '2026-10-31', 'q' => null, 'kode_akun' => '111']];
    }
}
