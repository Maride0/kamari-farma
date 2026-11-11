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
                'jenis_transaksi' => 'Konsultasi Dokter · Obat Racikan',
                'metode' => 'cash', 'pdf_subtotal' => 100000,
                'diskon_laporan' => 10000, 'pdf_total' => 90000,
            ]),
            'periodLabel' => '01/10/2026 - 31/10/2026',
            'filters' => ['method' => 'cash', 'q' => 'SALE'],
            'dailyLabel' => 'Total Transaksi Terbayar — 19/10/2026',
            'monthLabel' => 'Total Transaksi Terbayar — Oktober 2026',
            'dailyTotals' => ['subtotal' => $count * 100000, 'diskon' => $count * 10000, 'total' => $count * 90000],
            'monthTotals' => ['subtotal' => $count * 100000, 'diskon' => $count * 10000, 'total' => $count * 90000],
        ];
    }

    public function test_role_templates_share_complete_layout_and_non_repeating_summary(): void
    {
        $document = self::document();
        $admin = view('admin.laporan.penjualan-pdf', $document)->render();
        $this->assertSame($admin, view('kasir.laporan.penjualan-pdf', $document)->render());
        $this->assertStringContainsString('<title>Laporan Pendapatan</title>', $admin);
        $this->assertStringContainsString('<h1>LAPORAN PENDAPATAN</h1>', $admin);
        $this->assertStringNotContainsString('LAPORAN PENJUALAN', $admin);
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
            $this->assertStringContainsString('Konsultasi Dokter · Obat Racikan', preg_replace('/\s+/u', ' ', $page));
        }
        $this->assertSame(1, substr_count($text, 'Apotek Kamari Farma'));
        $this->assertSame(1, substr_count($text, 'Total Transaksi Terbayar — 19/10/2026'));
        $this->assertStringContainsString('Total Transaksi Terbayar — 19/10/2026', end($pages));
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
        $this->assertContains('LAPORAN PENDAPATAN', $texts);
        $this->assertContains('Periode Pembayaran: 01/10/2026 - 31/10/2026', $texts);
        $this->assertContains('Metode: CASH', $texts);
        $this->assertContains('Halaman 2 dari 3', $texts);
        $this->assertNotContains('Apotek Kamari Farma', $texts);
    }

    public function test_report_navigation_keeps_existing_routes_and_cashier_permissions(): void
    {
        $this->actingAs((new \App\Models\User)->forceFill(['id' => 1, 'name' => 'Admin', 'role' => 'admin']));
        $html = view('components.layouts.sidebar')->render();
        $this->assertStringContainsString('Laporan Pendapatan', $html);
        $this->assertStringContainsString('href="'.route('admin.laporan.penjualan').'"', $html);
        $this->assertStringNotContainsString('Laporan Penjualan', $html);
        $this->assertSame('admin/laporan/penjualan', \Illuminate\Support\Facades\Route::getRoutes()->getByName('admin.laporan.penjualan')->uri());

        $this->actingAs((new \App\Models\User)->forceFill(['id' => 2, 'name' => 'Kasir', 'role' => 'kasir']));
        $html = view('components.layouts.sidebar')->render();
        $this->assertStringNotContainsString('Laporan Penjualan', $html);
        $this->assertStringNotContainsString('Laporan Pendapatan', $html);
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('kasir.laporan.penjualan'));
    }

    public function test_both_html_report_templates_use_the_new_title_and_empty_state(): void
    {
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
        // The legacy cashier views have no live route; aliases here only let their
        // existing links render without changing application access or routing.
        foreach (['kasir.laporan.penjualan', 'kasir.laporan.penjualan.cetak'] as $name) {
            \Illuminate\Support\Facades\Route::get('/fixture/'.$name, fn () => '')->name($name);
        }
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
        foreach (['admin', 'kasir'] as $role) {
            $this->actingAs((new \App\Models\User)->forceFill(['id' => 1, 'name' => 'Fixture', 'role' => $role]));
            $html = view($role.'.laporan.penjualan', [
                'transactions' => new \Illuminate\Pagination\LengthAwarePaginator([], 0, 25),
                'filters' => [],
            ])->render();
            $this->assertStringContainsString('Laporan Pendapatan', $html);
            $this->assertStringContainsString('Cetak Laporan Pendapatan', $html);
            $this->assertStringContainsString('Tidak ada data pendapatan pada periode ini.', $html);
            $this->assertStringNotContainsString('Laporan Penjualan', $html);
            $this->assertStringContainsString('Total Transaksi Terbayar — Tanggal tidak tersedia', $html);
        }
        foreach (['Admin', 'Kasir'] as $area) {
            $controller = file_get_contents(app_path('Http/Controllers/'.$area.'/LaporanPenjualanController.php'));
            $this->assertStringContainsString("stream('laporan-pendapatan.pdf')", $controller);
            $this->assertStringNotContainsString("stream('laporan-penjualan.pdf')", $controller);
        }
    }

    public function test_seven_components_wrap_without_losing_labels_or_overflowing_pdf(): void
    {
        $components = 'Konsultasi Dokter · Laboratorium · Obat Siap Pakai · Obat Racikan · Bahan/Alat Medis · Bahan Kemasan · Jasa Racik';
        $document = self::document(1);
        $document['transactions'][0]->jenis_transaksi = $components;
        $html = view('admin.laporan.penjualan-pdf', $document)->render();
        $this->assertSame($html, view('kasir.laporan.penjualan-pdf', $document)->render());
        $this->assertStringContainsString('<td class="transaction-components">'.$components.'</td>', $html);
        foreach (['admin', 'kasir'] as $role) {
            $source = file_get_contents(resource_path('views/'.$role.'/laporan/penjualan.blade.php'));
            $this->assertStringContainsString('<colgroup>', $source);
            $this->assertStringNotContainsString('width: 240px;', $source);
            $this->assertStringContainsString('min-width: '.($role === 'admin' ? '1150' : '1040').'px; table-layout: fixed;', $source);
            $this->assertStringContainsString('overflow-x-auto', $source);
            $this->assertStringContainsString('word-break: normal;', $source);
            $this->assertStringContainsString('<td class="transaction-components px-4 py-3">{{ $trx->jenis_transaksi }}</td>', $source);
        }

        $pdf = app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', $document);
        $text = '';
        $lines = [];
        $pdf->setCallbacks([
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas) use (&$text, &$lines): void {
                if (! ($frame->get_node() instanceof \DOMText) || trim($frame->get_node()->nodeValue) === '') {
                    return;
                }
                $text .= $frame->get_node()->nodeValue.' ';
                $this->assertLessThanOrEqual($canvas->get_width() - 30, $frame->get_position()['x'] + $frame->get_margin_width());
                $parent = $frame->get_parent();
                while ($parent && ! ($parent->get_node() instanceof \DOMElement && $parent->get_node()->tagName === 'td')) {
                    $parent = $parent->get_parent();
                }
                if ($parent && $parent->get_node()->getAttribute('class') === 'transaction-components') {
                    $lines[] = $frame->get_position()['y'];
                }
            }],
        ]);
        $pdf->render();
        $this->assertStringContainsString($components, preg_replace('/\s+/u', ' ', $text));
        $this->assertGreaterThan(1, count(array_unique($lines)));
        $this->assertStringContainsString('90.000', $text);
    }

    public function test_compact_headers_preserve_payment_and_discount_semantics_and_settlement_form(): void
    {
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
        foreach (['kasir.laporan.penjualan', 'kasir.laporan.penjualan.cetak'] as $name) {
            \Illuminate\Support\Facades\Route::get('/fixture/'.$name, fn () => '')->name($name);
        }
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
        $document = self::document(1);
        $row = $document['transactions'][0];
        $row->jumlah_bruto = 100000;
        $row->jumlah_neto = 90000;
        $row->qrisPayoutEligible = true;
        $row->payoutPaymentId = 'PAYMENT-FIXTURE';
        $row->qrisPayoutSettled = false;
        $document['transactions'] = new \Illuminate\Pagination\LengthAwarePaginator([$row], 1, 25);
        $headers = ['Tanggal', 'No. Transaksi', 'Jenis Transaksi', 'Metode', 'Subtotal', 'Diskon', 'Total Tagihan'];
        foreach (['admin', 'kasir'] as $role) {
            $this->actingAs((new \App\Models\User)->forceFill(['id' => 1, 'name' => 'Fixture', 'role' => $role]));
            $html = view($role.'.laporan.penjualan', $document)->render();
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
            $xpath = new \DOMXPath($dom);
            $actual = [];
            foreach ($xpath->query('//table[contains(@class,"revenue-transactions")]//th') as $header) {
                $actual[] = $header->textContent;
            }
            $this->assertSame($role === 'admin' ? [...$headers, 'Aksi'] : $headers, $actual);
            foreach (['Tanggal pembayaran pelanggan', 'Subtotal sebelum diskon transaksi', 'Total tagihan setelah diskon transaksi'] as $meaning) {
                $this->assertStringContainsString($meaning, $html);
            }
            if ($role === 'admin') {
                $form = $xpath->query('//table//form')->item(0);
                $this->assertSame('POST', $form->getAttribute('method'));
                $this->assertSame(route('admin.pembayaran.settle-bank', 'PAYMENT-FIXTURE'), $form->getAttribute('action'));
                $this->assertStringContainsString("confirm('Tandai dana QRIS ini sudah masuk ke rekening bank?')", $form->getAttribute('onsubmit'));
                $this->assertSame(1, $xpath->query('.//input[@name="_token"]', $form)->length);
                $this->assertSame('Konfirmasi Dana Masuk', trim($xpath->query('.//button', $form)->item(0)->textContent));
            }
        }
        $pdf = view('admin.laporan.penjualan-pdf', self::document(1))->render();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$pdf);
        $xpath = new \DOMXPath($dom);
        $this->assertSame($headers, array_map(fn ($n) => $n->textContent, iterator_to_array($xpath->query('//table[contains(@class,"revenue-transactions")]//th'))));
        $this->assertStringNotContainsString('Konfirmasi Dana Masuk', $pdf);
    }

    public function test_empty_report_renders_without_new_metrics(): void
    {
        $document = self::document();
        $document['transactions'] = collect();
        $html = view('admin.laporan.penjualan-pdf', $document)->render();
        $this->assertStringContainsString('Tidak ada data pendapatan pada periode ini.', $html);
        $this->assertStringNotContainsString('PPN', $html);
        $this->assertStringStartsWith('%PDF-', app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', $document)->output());
    }
}
