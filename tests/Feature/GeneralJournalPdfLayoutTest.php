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
        foreach (['display: table-header-group', 'display: table-row-group', 'page-break-inside: avoid', 'break-inside: avoid', '@page :first',
            '@page { margin: 32mm 12mm 18mm; }', 'border: 1px solid #555', 'background: #eee',
            'Tanggal', 'Keterangan', 'Akun', 'Referensi', 'Debit', 'Kredit', 'Periode: 01/10/2026 s/d 31/10/2026'] as $text) {
            $this->assertStringContainsString($text, $admin);
        }
        $this->assertStringNotContainsString('page-break-after: avoid', $admin);
        $this->assertSame(1, substr_count($admin, 'class="report-header facility-header"'));
        $this->assertSame(1, substr_count($admin, '<thead>'));
        $this->assertSame(18, substr_count($admin, '<tbody class="journal-group">'));
        $this->assertSame(1, substr_count($admin, '<tbody class="journal-totals">'));
        $this->assertSame(1, substr_count($admin, '<td colspan="4">Jumlah</td>'));
        $this->assertStringNotContainsString('position: fixed', $admin);
        $this->assertStringNotContainsString('text/php', $admin);
    }

    public function test_multipage_render_preserves_existing_display_order_and_all_journal_rows(): void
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
        $this->assertStringContainsString('Jumlah Rp 18.000 Rp 18.000', $pages[$last]);
        $this->assertStringNotContainsString('Rp -', $all);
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
                $this->assertGreaterThanOrEqual($headerPage, $this->pageWith($pages, $token));
            }
            foreach (['Tanggal', 'Keterangan', 'Akun', 'Referensi', 'Debit', 'Kredit'] as $column) {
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
        $this->assertStringContainsString('Jumlah Rp 50.000 Rp 50.000', $pages[array_key_last($pages)]);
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
        $this->assertStringContainsString('Jumlah Rp 1.000 Rp 1.000', $pages[array_key_last($pages)]);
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

    public function test_pdf_has_six_contextual_columns_without_provider_or_status_metadata(): void
    {
        $document = self::document(1, 2);
        $entries = $document['entriesByGroup']['adjustment|GROUP-001'];
        $entries[0]['coa'] = ['nama_akun' => 'Kas / Bank'];
        $entries[0]['tgl_jurnal'] = '2026-10-05';
        $entries[0]['display_keterangan'] = 'INTERNAL-PROVIDER-METADATA';
        $entries[1]['display_keterangan'] = 'INTERNAL-PROVIDER-METADATA';
        $document['entriesByGroup'] = ['payment|PAY-SECRET' => $entries];
        $document['groupDisplays'] = ['payment|PAY-SECRET' => [
            'tanggal_jurnal' => '2026-10-06', 'tanggal_fmt' => '06/10/2026', 'display_ref' => 'ORD-SECRET-PROVIDER',
            'reference' => ['trx_no' => 'TRX-3', 'patient_name' => 'Pasien Uji', 'doctor_name' => 'Dokter Uji',
                'payment_method' => 'cash', 'payment_status' => 'Berhasil', 'order_id' => 'LONG-MIDTRANS-ORDER-SECRET',
                'invoice_no' => 'LONG-INVOICE-SECRET', 'gateway_transaction_id' => 'PROVIDER-SECRET'],
        ]];
        $before = serialize($document);
        $html = view('admin.laporan.jurnal-umum-pdf', $document)->render();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $headers = (new \DOMXPath($dom))->query('//thead/tr/th');
        $this->assertSame(['Tanggal', 'Referensi', 'Keterangan', 'Akun', 'Debit', 'Kredit'],
            array_map(fn ($node) => trim($node->textContent), iterator_to_array($headers)));
        foreach (['05/10/2026', 'TRX-000003', 'Penjualan', 'Dokter Uji', 'Tunai', '111 — Kas / Bank'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['Pasien Uji', 'PAY-SECRET', 'MIDTRANS', 'PROVIDER', 'INVOICE-SECRET', 'Berhasil', 'ref_type', 'ref_id'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
        $this->assertSame($before, serialize($document));
        foreach (['qris_payout' => 'Pencairan QRIS ke Bank', 'doctor_fee_settlement' => 'Pembayaran Honor Dokter'] as $type => $event) {
            $context = \App\View\JournalPdfContext::group($type.'|HF-123', ['display_ref' => 'HF-123',
                'reference' => ['doctor_name' => 'Dokter Uji', 'honor_period' => '2026-10', 'settlement_asset_name' => 'Bank']], []);
            $this->assertSame($event, $context['event']);
            $this->assertSame('HF-123', $context['reference']);
            if ($type === 'doctor_fee_settlement') {
                $this->assertStringContainsString('Dokter Uji', $context['secondary']);
                $this->assertStringContainsString('2026-10', $context['secondary']);
                $this->assertStringContainsString('Bank', $context['secondary']);
            }
        }
        $context = \App\View\JournalPdfContext::group('payment|SECRET', ['display_ref' => 'ORD-123', 'reference' => ['order_id' => 'ORD-123']], ['id' => 7]);
        $this->assertSame('JRN-7', $context['reference']);
        $context = \App\View\JournalPdfContext::group('payment|SECRET', ['display_ref' => 'INV-LONG-TECHNICAL-INVOICE'], ['id' => 8]);
        $this->assertSame('JRN-8', $context['reference']);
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
        $this->assertSame(['JURNAL UMUM', 'Periode: 01/10/2026 s/d 31/10/2026', 'Jenis: Penjualan'], array_slice($drawn, 0, 3));
        $this->assertStringStartsWith('Dicetak pada: ', $drawn[3]);
        $this->assertSame('Halaman 2 dari 3', $drawn[4]);
        $this->assertStringNotContainsString('APOTEK', implode(' ', $drawn));
        $document = self::document();
        $document['filters']['ref_type'] = null;
        $pdf = app(GeneralJournalPdfLayout::class)->render('kasir.laporan.jurnal-umum-pdf', $document);
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $drawn = [];
        $callback(2, 3, $canvas, $pdf->getDomPDF()->getFontMetrics());
        $this->assertStringNotContainsString('Jenis:', implode(' ', $drawn));
    }

    public function test_groups_use_remaining_page_space_with_reference_on_every_continuation_page(): void
    {
        $document = self::document();
        [$pdf, $pages] = $this->renderPages($document);
        $split = false;
        foreach (range(1, 18) as $group) {
            $suffix = str_pad((string) $group, 3, '0', STR_PAD_LEFT);
            $first = $this->pageWith($pages, 'ENTRY-'.$suffix.'-1 END');
            $last = $this->pageWith($pages, 'ENTRY-'.$suffix.'-4 END');
            $this->assertSame($first, $this->pageWith($pages, 'GROUP-'.$suffix));
            foreach (range($first, $last) as $page) {
                $this->assertStringContainsString('GROUP-'.$suffix, $pages[$page]);
            }
            $split = $split || $first !== $last;
        }
        $this->assertTrue($split, 'Rows may use remaining space rather than move the complete group.');
        $this->assertSame(18, substr_count(implode(' ', $pages), 'Penyesuaian'));
        $chainedHtml = str_replace('</style>', '.group-continue { page-break-after: avoid; }</style>',
            view('admin.laporan.jurnal-umum-pdf', $document)->render());
        $chained = app('dompdf.wrapper')->setPaper('A4', 'portrait')->loadHTML($chainedHtml);
        $chained->render();
        $this->assertLessThanOrEqual($chained->getDomPDF()->getCanvas()->get_page_count(), count($pages));
    }

    public function test_large_negative_and_decimal_amounts_and_totals_are_unbroken_and_inside_page(): void
    {
        $document = self::document(1, 2);
        $document['entriesByGroup']['adjustment|GROUP-001'][0]['debit'] = -123456789012345.25;
        $document['entriesByGroup']['adjustment|GROUP-001'][1]['kredit'] = -123456789012345.25;
        [$pdf, $pages] = $this->renderPages($document);
        $all = implode(' ', $pages);
        $this->assertSame(4, substr_count($all, 'Rp -123.456.789.012.345,25'));
        $this->assertStringContainsString('Jumlah Rp -123.456.789.012.345,25 Rp -123.456.789.012.345,25', $all);
    }

    public function test_long_account_and_description_continuations_retain_reference_and_heading_with_first_row(): void
    {
        $document = self::document(1, 2);
        $document['entriesByGroup']['adjustment|GROUP-001'][0]['nama_akun'] = str_repeat('Nama akun historis panjang ', 200).'LASTACCOUNT';
        $document['entriesByGroup']['adjustment|GROUP-001'][0]['display_keterangan'] = str_repeat('Deskripsi historis panjang ', 200).'LASTDESCRIPTION';
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertGreaterThan(1, count($pages));
        foreach ($pages as $page) {
            if (str_contains($page, 'historis')) {
                $this->assertStringContainsString('GROUP-001', $page);
            }
        }
        $this->assertSame($this->pageWith($pages, 'Penyesuaian'), $this->pageWith($pages, '111'));
        $this->assertStringContainsString('LASTACCOUNT', implode(' ', $pages));
        $this->assertStringContainsString('LASTDESCRIPTION', implode(' ', $pages));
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
                    $parent = $frame->get_node()->parentNode;
                    if ($parent instanceof \DOMElement && in_array($parent->getAttribute('class'), ['col-debit', 'col-kredit'], true)
                        && str_starts_with(trim($frame->get_node()->nodeValue), 'Rp')) {
                        // A whole currency value must be a single rendered text frame.
                        $this->assertMatchesRegularExpression('/^Rp -?[0-9.,]+$/', trim($frame->get_node()->nodeValue));
                        $this->assertGreaterThanOrEqual(12 * 72 / 25.4, $position['x']);
                        $this->assertLessThanOrEqual($canvas->get_width() - 12 * 72 / 25.4,
                            $position['x'] + $frame->get_margin_width());
                    }
                    $this->assertGreaterThanOrEqual(0, $position['y']);
                    $this->assertLessThanOrEqual($canvas->get_height() - 18 * 72 / 25.4, $position['y'] + $frame->get_margin_height());
                    if ($page > 1) {
                        $this->assertGreaterThanOrEqual(32 * 72 / 25.4, $position['y']);
                    }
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
