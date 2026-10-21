<?php

namespace Tests\Feature;

use App\Services\PrescriptionPdfLayout;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Tests\TestCase;

class PrescriptionPdfLayoutTest extends TestCase
{
    public function test_html_groups_logical_blocks_without_repeating_full_identity_or_signature(): void
    {
        $document = self::document();
        $html = view('dokter.ui.eresep_pdf', $document)->render();
        foreach (['page-break-inside: avoid', 'break-inside: avoid', 'page-break-after: avoid', 'orphans: 2', 'widows: 2', '@page :first'] as $rule) {
            $this->assertStringContainsString($rule, $html);
        }
        $this->assertSame(1, substr_count($html, 'class="facility-header"'));
        $this->assertSame(1, substr_count($html, 'class="signature print-block"'));
        $this->assertSame(3, substr_count($html, 'class="medicine print-block ordinary-item"'));
        $this->assertSame(1, substr_count($html, 'class="medicine print-block racikan-block"'));
        $this->assertMatchesRegularExpression('/ordinary-item">\s*<h2>OBAT<\/h2>/', $html);
        foreach (['RACIKAN: RacikanUtuh', 'Jumlah: 10 bungkus', 'Komposisi per bungkus:',
            'IngredientFirst — 0,25 tablet', 'IngredientLast — 0,5 tablet', 'Catatan Bahan: Dosis bahan',
            'Catatan: Catatan bahan', 'Aturan pakai: AturanRacikan', 'Catatan racikan: AkhirRacikan',
            'Catatan resep: CatatanResep', 'Dokter Penulis Resep', 'SIP-DOKTER'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('position: fixed', $html);
    }

    public function test_compact_header_and_identity_columns_keep_a_short_prescription_and_signature_on_one_page(): void
    {
        $document = self::document();
        $document['items'] = array_slice($document['items'], 0, 1);
        $document['compounds'] = [];
        $html = view('dokter.ui.eresep_pdf', $document)->render();
        foreach (['class="facility-table"', 'class="logo-cell"', 'class="facility-copy"', 'class="identity-columns"', 'class="patient-column"', 'class="doctor-column"'] as $marker) $this->assertStringContainsString($marker, $html);
        foreach (['width: 27%; vertical-align: middle', 'width: 73%', 'width: 25mm; height: auto', 'font-size: 16pt; font-weight: bold', 'border-bottom: 1px solid #000', 'APOTEK LAYOUT TEST', 'Alamat Apotek untuk fixture cetak', '021-TEST', 'SIA-TEST'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertSame(1, $this->pageWith($pages, 'Dokter Penulis Resep'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ordinaryCounts')]
    public function test_multipage_pdf_keeps_racikan_and_signature_together_and_preserves_contents(int $ordinaryCount): void
    {
        $document = self::document();
        $document['items'] = array_slice($document['items'], 0, $ordinaryCount);
        foreach ($document['items'] as &$item) $item['notes'] .= str_repeat("\nCatatan lanjutan obat.", 32);
        unset($item);
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertGreaterThanOrEqual(2, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertStringStartsWith('%PDF-', $pdf->output());
        $this->assertSame(1, $this->occurrences($pages, 'APOTEK LAYOUT TEST'));
        $this->assertSame(1, $this->occurrences($pages, 'Dokter Penulis Resep'));
        $this->assertSame(1, $this->occurrences($pages, 'OBAT'));
        $racikanPage = $this->pageWith($pages, 'RacikanUtuh');
        $this->assertGreaterThan(1, $racikanPage);
        foreach (['IngredientFirst', 'IngredientLast', 'AturanRacikan', 'AkhirRacikan'] as $text) {
            $this->assertSame($racikanPage, $this->pageWith($pages, $text));
        }
        $signaturePage = $this->pageWith($pages, 'Dokter Penulis Resep');
        $this->assertSame(array_key_last($pages), $signaturePage);
        $this->assertStringContainsString('SIP-DOKTER', $pages[$signaturePage]);
        $this->assertStringContainsString('____________________________', $pages[$signaturePage]);
        for ($index = 1; $index <= $ordinaryCount; $index++) {
            $itemPage = $this->pageWith($pages, 'Obat'.$index);
            $this->assertSame($itemPage, $this->pageWith($pages, 'CatatanObat'.$index));
            $this->assertStringContainsString('Jumlah: 10 tablet', $pages[$itemPage]);
        }
    }

    public static function ordinaryCounts(): array
    {
        return [[1], [3]];
    }

    public function test_oversized_racikan_and_ordinary_item_split_naturally_without_losing_tail_content(): void
    {
        foreach (['ordinary', 'racikan'] as $kind) {
            $document = self::document();
            $document['items'] = [];
            if ($kind === 'ordinary') {
                $document['items'] = [['name' => 'ObatPanjang', 'quantity' => '10', 'unit' => 'tablet', 'dose' => null,
                    'instructions' => null, 'notes' => str_repeat("Baris panjang catatan obat.\n", 100).'AkhirObatPanjang']];
                $document['compounds'] = [];
                $first = 'ObatPanjang';
                $last = 'AkhirObatPanjang';
            } else {
                $document['compounds'][0]['ingredients'] = [];
                for ($index = 0; $index < 70; $index++) {
                    $document['compounds'][0]['ingredients'][] = ['name' => 'BahanPanjang'.$index, 'quantity' => '0.25', 'unit' => 'tablet', 'dose' => 'Dosis bahan', 'notes' => 'Catatan bahan'];
                }
                $first = 'BahanPanjang0';
                $last = 'BahanPanjang69';
            }
            [$pdf, $pages] = $this->renderPages($document);
            $this->assertGreaterThan($this->pageWith($pages, $first), $this->pageWith($pages, $last));
            $this->assertSame(1, $this->occurrences($pages, $last));
            $this->assertSame(1, $this->occurrences($pages, 'Dokter Penulis Resep'));
            $this->assertStringStartsWith('%PDF-', $pdf->output());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('structuredCounts')]
    public function test_structured_clinical_blocks_fit_or_continue_without_losing_signature(int $count): void
    {
        $document = self::document();
        $document['items'] = [];
        $document['compounds'][0]['ingredients'] = [];
        for ($index = 0; $index < $count; $index++) {
            $document['compounds'][0]['ingredients'][] = ['name' => 'StructuredIngredient'.$index,
                'quantity' => '0.25', 'unit' => 'TABLET', 'dose' => null, 'notes' => null,
                'clinical' => ['dose' => '125 mg', 'strength' => '500 mg/TABLET', 'equivalent' => '0,25 TABLET', 'output_unit' => 'bungkus']];
        }
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertStringStartsWith('%PDF-', $pdf->output());
        if ($count === 1) {
            $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
            $this->assertSame(1, $this->pageWith($pages, 'Dokter Penulis Resep'));
        } else {
            $this->assertGreaterThan(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
            $this->assertGreaterThan(1, $this->pageWith($pages, 'StructuredIngredient'.($count - 1)));
        }
        $this->assertSame($count, $this->occurrences($pages, '125 mg/bungkus'));
        $this->assertSame($count, $this->occurrences($pages, '0,25 TABLET/bungkus'));
        $this->assertSame(1, $this->occurrences($pages, 'Dokter Penulis Resep'));
        $this->assertSame(array_key_last($pages), $this->pageWith($pages, 'Dokter Penulis Resep'));
    }

    public static function structuredCounts(): array { return [[1], [40]]; }

    public function test_continuation_callback_skips_first_page_and_draws_only_compact_identity_later(): void
    {
        $pdf = app(PrescriptionPdfLayout::class)->render(self::document());
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $canvas = \Mockery::mock(Canvas::class);
        $canvas->shouldReceive('get_width')->andReturn(595.28);
        $drawn = [];
        $canvas->shouldReceive('text')->andReturnUsing(function (...$arguments) use (&$drawn) { $drawn[] = $arguments[2]; });
        $metrics = $pdf->getDomPDF()->getFontMetrics();
        $callback(1, 2, $canvas, $metrics);
        $this->assertSame([], $drawn);
        $callback(2, 2, $canvas, $metrics);
        $this->assertSame(['RESEP — ERSP-LAYOUT', 'Halaman 2 dari 2', 'Pasien Layout'], $drawn);
    }

    private function renderPages(array $document): array
    {
        $pdf = app(PrescriptionPdfLayout::class)->render($document);
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pages = [];
        $pdf->setCallbacks([
            ['event' => 'end_document', 'f' => $callback],
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas, FontMetrics $metrics) use (&$pages) {
                if ($frame->get_node() instanceof \DOMText) {
                    $page = $canvas->get_page_number();
                    $pages[$page] = ($pages[$page] ?? '').$frame->get_node()->nodeValue.' ';
                }
            }],
        ]);
        $pdf->render();

        return [$pdf, $pages];
    }

    private function pageWith(array $pages, string $text): int
    {
        foreach ($pages as $page => $content) {
            if (str_contains($content, $text)) {
                return $page;
            }
        }
        $this->fail('Missing PDF content: '.$text);
    }

    private function occurrences(array $pages, string $text): int
    {
        return substr_count(implode(' ', $pages), $text);
    }

    /** Synthetic document; no application database access or clinical record changes. */
    public static function document(): array
    {
        $items = [];
        for ($index = 1; $index <= 3; $index++) {
            $items[] = ['name' => 'Obat'.$index, 'quantity' => '10', 'unit' => 'tablet', 'dose' => 'DosisObat'.$index,
                'instructions' => 'Aturan pakai obat sesuai catatan dokter.', 'notes' => 'CatatanObat'.$index];
        }

        return [
            'facility' => ['name' => 'APOTEK LAYOUT TEST', 'address' => 'Alamat Apotek untuk fixture cetak', 'phone' => '021-TEST', 'sia' => 'SIA-TEST'],
            'number' => 'ERSP-LAYOUT', 'date' => '18/10/2026',
            'patient' => ['name' => 'Pasien Layout', 'number' => 'RM-LAYOUT', 'dob' => '01/01/2000', 'age' => 26, 'sex' => 'Perempuan', 'weight' => 55],
            'doctor' => ['name' => 'Dokter Layout', 'sip' => 'SIP-DOKTER'], 'items' => $items,
            'compounds' => [['name' => 'RacikanUtuh', 'quantity' => '10', 'unit' => 'bungkus',
                'ingredients' => [
                    ['name' => 'IngredientFirst', 'quantity' => '0.25', 'unit' => 'tablet', 'dose' => 'Dosis bahan', 'notes' => 'Catatan bahan'],
                    ['name' => 'IngredientLast', 'quantity' => '0.5', 'unit' => 'tablet', 'dose' => null, 'notes' => null],
                ], 'instructions' => 'AturanRacikan', 'notes' => 'AkhirRacikan']],
            'notes' => 'CatatanResep',
        ];
    }
}
