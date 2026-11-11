<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\LaporanAkuntansiController;
use App\Models\JurnalEntry;
use App\Models\User;
use App\Services\GeneralJournalPdfLayout;
use App\Services\GeneralLedgerPdfLayout;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\JournalReportSchema;
use Tests\TestCase;

class AccountingReportDatePresentationTest extends TestCase
{
    public static function dates(): array
    {
        return [
            'date only' => ['2026-10-20', '20/10/2026'],
            'local midnight' => ['2026-10-20T00:00:00+07:00', '20/10/2026'],
            'serialized midnight' => ['2026-10-19T17:00:00.000000Z', '20/10/2026'],
            'local datetime' => ['2026-10-20 00:00:00', '20/10/2026'],
            'UTC before Jakarta midnight' => ['2026-10-19T16:59:59Z', '19/10/2026'],
            'month boundary' => ['2026-10-31T17:00:00Z', '01/11/2026'],
            'year boundary' => ['2025-12-31T17:00:00Z', '01/01/2026'],
            'leap date only' => ['2024-02-29', '29/02/2024'],
        ];
    }

    #[DataProvider('dates')]
    public function test_pdf_formats_date_only_and_datetime_values_with_their_business_date(string $value, string $expected): void
    {
        $document = GeneralJournalPdfLayoutTest::document(1, 2);
        foreach ($document['entriesByGroup']['adjustment|GROUP-001'] as &$entry) {
            $entry['tgl_jurnal'] = $value;
        }
        unset($entry);
        foreach (['admin', 'kasir'] as $role) {
            $html = view($role.'.laporan.jurnal-umum-pdf', $document)->render();
            $dom = new DOMDocument;
            @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
            $cells = (new DOMXPath($dom))->query('//td[@class="col-date"]');
            $this->assertCount(2, $cells);
            foreach ($cells as $cell) {
                $this->assertSame($expected, trim($cell->textContent));
            }
        }
    }

    public function test_serialized_models_match_journal_and_ledger_html_and_rendered_pdf_without_writes(): void
    {
        JournalReportSchema::create();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        foreach (['2026-01-01', '2026-10-20', '2026-11-01', '2026-12-31'] as $index => $date) {
            foreach (['111' => 'D', '411' => 'K'] as $code => $side) {
                DB::table('jurnal_entries')->insert(['tgl_jurnal' => $date, 'ref_type' => 'adjustment', 'ref_id' => 'DOC-'.$index,
                    'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => 100, 'keterangan' => 'Catatan asli']);
            }
        }
        $before = DB::table('jurnal_entries')->orderBy('id')->get()->toJson();
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk();
        $payload = $response->original->getData();
        $pdf = app(GeneralJournalPdfLayout::class)->render('admin.laporan.jurnal-umum-pdf', $payload);
        $text = $this->renderedText($pdf);
        $controller = app(LaporanAkuntansiController::class);
        $filters = ['from' => '2026-01-01', 'to' => '2026-12-31', 'q' => null, 'kode_akun' => '111', 'ref_type' => null];
        $ledger = $this->get(route('admin.laporan.buku-besar', $filters))->assertOk();
        $ledgerPayload = (new ReflectionMethod($controller, 'buildAdminLedgerPayload'))->invoke($controller, $filters, false);
        $ledgerText = $this->renderedText(app(GeneralLedgerPdfLayout::class)->render($ledgerPayload));
        foreach (JurnalEntry::all() as $entry) {
            $expected = CarbonImmutable::parse($entry->getRawOriginal('tgl_jurnal'));
            $response->assertSee($expected->format('d-m-Y'));
            $ledger->assertSee($expected->format('d-m-Y'));
            $this->assertStringContainsString($expected->format('d/m/Y'), $text);
            $this->assertStringContainsString($expected->format('d-m-Y'), preg_replace('/\s+/u', '', $ledgerText));
        }
        $this->assertStringNotContainsString('19/10/2026', $text);
        $this->assertSame($before, DB::table('jurnal_entries')->orderBy('id')->get()->toJson());
    }

    public function test_internal_labels_are_replaced_without_reclassifying_events(): void
    {
        JournalReportSchema::create();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        foreach (['revenue', 'doctor_fee'] as $type) {
            DB::table('jurnal_entries')->insert(['tgl_jurnal' => '2026-10-20', 'ref_type' => $type, 'ref_id' => 'DOC-'.$type,
                'kode_akun' => '111', 'posisi_dr_cr' => 'D', 'nominal' => 100, 'keterangan' => 'Catatan asli']);
        }
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk();
        $response->assertDontSee('(Legacy)')->assertSee('Pengakuan Penjualan')->assertSee('Pembayaran Jasa Dokter per Transaksi');
        foreach (['revenue' => 'Pengakuan Penjualan', 'doctor_fee' => 'Pembayaran Jasa Dokter per Transaksi'] as $type => $label) {
            $context = \App\View\JournalPdfContext::group($type.'|DOC', ['display_ref' => 'DOC'], ['id' => 1]);
            $this->assertSame($label, $context['event']);
            $document = GeneralJournalPdfLayoutTest::document(1, 100);
            $document['filters']['ref_type'] = $type;
            $pdf = app(GeneralJournalPdfLayout::class)->render('admin.laporan.jurnal-umum-pdf', $document);
            $drawn = [];
            $canvas = \Mockery::mock(\Dompdf\Canvas::class);
            $canvas->shouldReceive('get_height')->andReturn(842);
            $canvas->shouldReceive('get_width')->andReturn(595);
            $canvas->shouldReceive('text')->andReturnUsing(function ($x, $y, $text) use (&$drawn) {
                $drawn[] = $text;
            });
            $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
            $callback(2, 3, $canvas, $pdf->getDomPDF()->getFontMetrics());
            $this->assertContains('Jenis: '.$label, $drawn);
            $this->assertStringNotContainsString('Legacy', implode(' ', $drawn));
        }
    }

    private function renderedText($pdf): string
    {
        $text = '';
        $callbacks = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pdf->setCallbacks([['event' => 'end_document', 'f' => $callbacks],
            ['event' => 'end_frame', 'f' => function ($frame) use (&$text) {
                if ($frame->get_node() instanceof \DOMText) {
                    $text .= $frame->get_node()->nodeValue.' ';
                }
            }]]);
        $pdf->render();

        return $text;
    }
}
