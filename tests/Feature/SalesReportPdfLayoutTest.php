<?php

namespace Tests\Feature;

use App\Services\SalesReportPdfLayout;
use Dompdf\Canvas;
use Tests\TestCase;

class SalesReportPdfLayoutTest extends TestCase
{
    public static function document(int $count = 105): array
    {
        return [
            'transactions' => collect(range(1, $count))->map(fn ($i) => (object) [
                'no_transaksi' => sprintf('SALE-%03d', $i),
                'report_payment_at' => '2026-10-19',
                'jenis_transaksi' => 'Campuran dengan keterangan lengkap',
                'metode' => 'cash', 'pdf_subtotal' => 100000,
                'diskon_laporan' => 10000, 'pdf_total' => 90000,
            ]),
            'periodLabel' => '01/10/2026 - 31/10/2026',
            'filters' => ['method' => 'cash', 'q' => 'SALE'],
            'dailyLabel' => 'Total Penjualan Hari Ini',
            'monthLabel' => 'Total Penjualan Bulan October 2026',
            'dailyTotals' => ['subtotal' => $count * 100000, 'diskon' => $count * 10000, 'total' => $count * 90000],
            'monthTotals' => ['subtotal' => $count * 100000, 'diskon' => $count * 10000, 'total' => $count * 90000],
        ];
    }

    public function test_role_templates_share_complete_layout_and_non_repeating_summary(): void
    {
        $document = self::document();
        $admin = view('admin.laporan.penjualan-pdf', $document)->render();
        $this->assertSame($admin, view('kasir.laporan.penjualan-pdf', $document)->render());
        foreach (['table-header-group', 'page-break-inside: avoid', 'break-inside: avoid', '<thead>', 'report-summary'] as $rule) {
            $this->assertStringContainsString($rule, $admin);
        }
        $this->assertSame(1, substr_count($admin, 'Apotek Kamari Farma'));
        $this->assertSame(1, substr_count($admin, $document['dailyLabel']));
        $this->assertSame(1, substr_count($admin, $document['monthLabel']));
        $this->assertStringNotContainsString('<tfoot>', $admin);
        $this->assertStringContainsString('10.500.000', $admin);
        $this->assertStringContainsString('9.450.000', $admin);
        $this->assertLessThan(strpos($admin, $document['dailyLabel']), strpos($admin, 'SALE-105'));
    }

    public function test_multi_page_pdf_keeps_all_rows_ordered_and_summary_only_at_end(): void
    {
        $pdf = app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', self::document());
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pages = [];
        $pdf->setCallbacks([
            ['event' => 'end_document', 'f' => $callback],
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas) use (&$pages): void {
                $node = $frame->get_node();
                if ($node instanceof \DOMText && trim($node->nodeValue) !== '') {
                    $pages[$canvas->get_page_number()] = ($pages[$canvas->get_page_number()] ?? '').$node->nodeValue.' ';
                    $this->assertLessThan($canvas->get_height() - 30, $frame->get_position()['y'] + $frame->get_margin_height());
                }
            }],
        ]);
        $pdf->render();
        $this->assertGreaterThanOrEqual(3, count($pages));
        $text = implode(' ', $pages);
        $last = -1;
        foreach (range(1, 105) as $i) {
            $token = sprintf('SALE-%03d', $i);
            $this->assertSame(1, substr_count($text, $token));
            $position = strpos($text, $token);
            $this->assertGreaterThan($last, $position);
            $last = $position;
        }
        foreach ($pages as $page) {
            $this->assertStringContainsString('Tanggal', $page);
            $this->assertStringContainsString('Campuran dengan keterangan lengkap', preg_replace('/\s+/u', ' ', $page));
        }
        $this->assertSame(1, substr_count($text, 'Apotek Kamari Farma'));
        $this->assertSame(1, substr_count($text, 'Total Penjualan Hari Ini'));
        $this->assertStringContainsString('Total Penjualan Hari Ini', end($pages));
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_continuation_callback_uses_period_method_and_page_count(): void
    {
        $pdf = app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', self::document());
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $canvas = \Mockery::mock(Canvas::class);
        $canvas->shouldReceive('get_width')->andReturn(595.28);
        $canvas->shouldReceive('get_height')->andReturn(841.89);
        $texts = [];
        $canvas->shouldReceive('text')->andReturnUsing(function ($x, $y, $text) use (&$texts): void {
            $texts[] = $text;
        });
        $callback(2, 3, $canvas, $pdf->getDomPDF()->getFontMetrics());
        $this->assertContains('LAPORAN PENJUALAN', $texts);
        $this->assertContains('Periode Pembayaran: 01/10/2026 - 31/10/2026', $texts);
        $this->assertContains('Metode: CASH', $texts);
        $this->assertContains('Halaman 2 dari 3', $texts);
        $this->assertNotContains('Apotek Kamari Farma', $texts);
    }

    public function test_empty_report_renders_without_new_metrics(): void
    {
        $document = self::document();
        $document['transactions'] = collect();
        $html = view('admin.laporan.penjualan-pdf', $document)->render();
        $this->assertStringContainsString('Tidak ada data penjualan pada periode ini.', $html);
        $this->assertStringNotContainsString('PPN', $html);
        $this->assertStringStartsWith('%PDF-', app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', $document)->output());
    }
}
