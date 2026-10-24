<?php

namespace Tests\Feature;

use App\Services\GeneralJournalPdfLayout;
use Dompdf\Canvas;
use Tests\TestCase;

class GeneralJournalPdfLayoutTest extends TestCase
{
    public function test_admin_cashier_share_identical_columns_metadata_and_single_total_structure(): void
    {
        $document = self::document();
        $admin = view('admin.laporan.jurnal-umum-pdf', $document)->render();
        $cashier = view('kasir.laporan.jurnal-umum-pdf', $document)->render();
        $this->assertSame($admin, $cashier);
        foreach (['Jenis Jurnal:', 'Pasien:', 'Dokter:', 'No. Transaksi:', 'Tanggal Pembayaran:', 'Invoice / Order:'] as $metadata) {
            $this->assertStringNotContainsString($metadata, $admin);
        }
        foreach (['display: table-header-group', 'display: table-row-group', 'page-break-after: avoid',
            'break-after: avoid', 'page-break-inside: avoid', 'break-inside: avoid', '@page :first',
            'Tanggal', 'Kode Akun dan Keterangan', 'Referensi', 'Debit', 'Kredit', 'Periode: 01/10/2026 s/d 31/10/2026'] as $text) {
            $this->assertStringContainsString($text, $admin);
        }
        $this->assertSame(1, substr_count($admin, 'class="report-header facility-header"'));
        $this->assertSame(1, substr_count($admin, '<thead>'));
        $this->assertSame(18, substr_count($admin, '<tbody class="journal-group">'));
        $this->assertSame(1, substr_count($admin, '<tbody class="journal-totals">'));
        $this->assertSame(1, substr_count($admin, '<td colspan="2">Jumlah</td>'));
        $this->assertStringNotContainsString('position: fixed', $admin);
        $this->assertStringNotContainsString('text/php', $admin);
    }

    public function test_three_page_render_preserves_existing_display_order_and_small_journal_groups(): void
    {
        $document = self::document();
        $before = serialize($document);
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertGreaterThanOrEqual(3, count($pages));
        $this->assertStringStartsWith('%PDF-', $pdf->output());
        $all = implode(' ', $pages);
        $this->assertSame(1, substr_count($all, 'APOTEK KAMARI FARMA'));
        $this->assertSame(1, substr_count($all, 'LAPORAN JURNAL UMUM'));
        $this->assertSame(1, substr_count($all, 'Jumlah'));
        $last = array_key_last($pages);
        $this->assertStringContainsString('Jumlah 18.000 18.000', $pages[$last]);
        $previous = -1;
        // Preserve the PDF's existing ascending date/reference sort, despite reversed input.
        for ($group = 1; $group <= 18; $group++) {
            $suffix = str_pad((string) $group, 3, '0', STR_PAD_LEFT);
            $headerPage = $this->pageWith($pages, 'GROUP-'.$suffix);
            for ($row = 1; $row <= 4; $row++) {
                $token = 'ENTRY-'.$suffix.'-'.$row;
                $this->assertSame(1, substr_count($all, $token));
                $position = strpos($all, $token);
                $this->assertGreaterThan($previous, $position);
                $previous = $position;
                $this->assertSame($headerPage, $this->pageWith($pages, $token));
            }
            foreach (['Tanggal', 'Kode Akun dan Keterangan', 'Referensi', 'Debit', 'Kredit'] as $column) {
                $this->assertStringContainsString($column, $pages[$headerPage]);
            }
        }
        $this->assertSame($before, serialize($document));
    }

    public function test_group_taller_than_page_splits_without_missing_entries_or_repeating_totals(): void
    {
        $document = self::document(1, 100);
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertGreaterThanOrEqual(3, count($pages));
        $all = implode(' ', $pages);
        for ($row = 1; $row <= 100; $row++) {
            $this->assertSame(1, substr_count($all, 'ENTRY-001-'.$row.' END'));
        }
        $this->assertSame(1, substr_count($all, 'Jumlah'));
        $this->assertStringContainsString('Jumlah 50.000 50.000', $pages[array_key_last($pages)]);
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_exceptionally_long_description_continues_without_clipping_or_changing_amounts(): void
    {
        $document = self::document(1, 2);
        $description = str_repeat('LONGDESCRIPTION words preserved. ', 350).'LASTDESCRIPTION';
        $document['entriesByGroup']['adjustment|GROUP-001'][0]['display_keterangan'] = $description;
        [$pdf, $pages, $descriptions] = $this->renderPages($document);
        $expectedDescriptions = $description.$document['entriesByGroup']['adjustment|GROUP-001'][1]['display_keterangan'];
        $this->assertSame(preg_replace('/\s+/u', '', $expectedDescriptions), preg_replace('/\s+/u', '', $descriptions));
        $this->assertGreaterThanOrEqual(2, count($pages));
        // Physical continuation rows contain only text; the logical amounts are still counted once.
        $all = implode(' ', $pages);
        $this->assertStringContainsString('LASTDESCRIPTION', $all);
        $this->assertSame(1, substr_count($all, 'Jumlah'));
        $this->assertStringContainsString('Jumlah 1.000 1.000', $pages[array_key_last($pages)]);
        $this->assertSame($description, $document['entriesByGroup']['adjustment|GROUP-001'][0]['display_keterangan']);
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_both_role_templates_render_the_same_pdf_body_without_exposing_new_routes(): void
    {
        $document = self::document(1);
        [$admin, $adminPages] = $this->renderPages($document);
        [$cashier, $cashierPages] = $this->renderPages($document, 'kasir.laporan.jurnal-umum-pdf');
        $this->assertSame($adminPages, $cashierPages);
        $this->assertStringStartsWith('%PDF-', $admin->output());
        $this->assertStringStartsWith('%PDF-', $cashier->output());
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('kasir.laporan.jurnal-umum.cetak'));
    }

    public function test_open_ended_pdf_periods_never_render_dash_to_dash(): void
    {
        $document = self::document(1);
        $document['filters']['from'] = null;
        $document['filters']['to'] = null;
        $html = view('admin.laporan.jurnal-umum-pdf', $document)->render();
        $this->assertStringContainsString('Periode: Semua tanggal', $html);
        $this->assertStringNotContainsString('Periode: - s/d -', $html);
    }

    public function test_callbacks_skip_full_header_and_show_only_selected_period_type_and_page_identity(): void
    {
        $document = self::document();
        $document['filters']['ref_type'] = 'sales';
        $pdf = app(GeneralJournalPdfLayout::class)->render('admin.laporan.jurnal-umum-pdf', $document);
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
        $this->assertSame(['JURNAL UMUM', 'Periode: 01/10/2026 s/d 31/10/2026', 'Jenis: Penjualan', 'Halaman 2 dari 3'], array_slice($drawn, 0, 4));
        $this->assertStringNotContainsString('APOTEK', implode(' ', $drawn));
        $document = self::document();
        $document['filters']['ref_type'] = null;
        $pdf = app(GeneralJournalPdfLayout::class)->render('kasir.laporan.jurnal-umum-pdf', $document);
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $drawn = [];
        $callback(2, 3, $canvas, $pdf->getDomPDF()->getFontMetrics());
        $this->assertStringNotContainsString('Jenis:', implode(' ', $drawn));
    }

    private function renderPages(array $document, string $view = 'admin.laporan.jurnal-umum-pdf'): array
    {
        $pdf = app(GeneralJournalPdfLayout::class)->render($view, $document);
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pages = [];
        $descriptions = '';
        $pdf->setCallbacks([
            ['event' => 'end_document', 'f' => $callback],
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas) use (&$pages, &$descriptions) {
                if ($frame->get_node() instanceof \DOMText && trim($frame->get_node()->nodeValue) !== '') {
                    if ($frame->get_node()->parentNode instanceof \DOMElement && $frame->get_node()->parentNode->getAttribute('class') === 'keterangan-line') {
                        $descriptions .= $frame->get_node()->nodeValue;
                    }
                    $page = $canvas->get_page_number();
                    $pages[$page] = ($pages[$page] ?? '').$frame->get_node()->nodeValue.' ';
                    $position = $frame->get_position();
                    $this->assertGreaterThanOrEqual(0, $position['y']);
                    $this->assertLessThanOrEqual($canvas->get_height() - 30, $position['y'] + $frame->get_margin_height());
                }
            }],
        ]);
        $pdf->render();

        return [$pdf, array_map(fn ($text) => preg_replace('/\s+/u', ' ', $text), $pages), $descriptions];
    }

    private function pageWith(array $pages, string $token): int
    {
        foreach ($pages as $page => $text) {
            if (str_contains($text, $token)) {
                return $page;
            }
        }
        $this->fail('Missing journal content '.$token);
    }

    /** Synthetic prebuilt payload only; no application database reads/writes. */
    public static function document(int $count = 18, int $rows = 4): array
    {
        $entries = [];
        $displays = [];
        for ($group = $count; $group >= 1; $group--) {
            $suffix = str_pad((string) $group, 3, '0', STR_PAD_LEFT);
            $key = 'adjustment|GROUP-'.$suffix;
            $entries[$key] = [];
            for ($row = 1; $row <= $rows; $row++) {
                $debit = $row === 1 && $rows === 4 ? 1000 : ($rows !== 4 && $row <= $rows / 2 ? 1000 : 0);
                $credit = $rows === 4 ? ([2 => 400, 3 => 350, 4 => 250][$row] ?? 0) : ($row > $rows / 2 ? 1000 : 0);
                $entries[$key][] = ['kode_akun' => $debit ? '111' : '411', 'nama_akun' => $debit ? 'Kas' : 'Pendapatan',
                    'debit' => $debit, 'kredit' => $credit, 'display_keterangan' => 'ENTRY-'.$suffix.'-'.$row.' END deskripsi jurnal lengkap.'];
            }
            $displays[$key] = ['tanggal_jurnal' => '2026-10-06', 'tanggal_fmt' => '06/10/2026', 'display_ref' => 'GROUP-'.$suffix,
                'jenis_label' => 'Penyesuaian', 'reference' => []];
        }

        return ['entriesByGroup' => $entries, 'groupDisplays' => $displays, 'groupTotals' => [], 'groups' => collect(), 'references' => [],
            'filters' => ['from' => '2026-10-01', 'to' => '2026-10-31', 'ref_type' => null, 'kode_akun' => null, 'q' => null]];
    }
}
