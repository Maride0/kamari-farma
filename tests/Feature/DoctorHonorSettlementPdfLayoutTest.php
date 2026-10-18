<?php

namespace Tests\Feature;

use App\Models\DoctorFeeSettlement;
use App\Models\DoctorFeeSettlementDetail;
use App\Services\DoctorHonorSettlementPdfLayout;
use Dompdf\Canvas;
use Tests\TestCase;

class DoctorHonorSettlementPdfLayoutTest extends TestCase
{
    public function test_html_preserves_columns_and_groups_single_header_summary_and_signatures(): void
    {
        $html = view('admin.laporan.doctor-honor-settlement-pdf', self::document())->render();
        foreach (['display: table-header-group', 'display: table-row-group', 'page-break-inside: auto',
            'page-break-inside: avoid', 'break-inside: avoid', 'page-break-after: avoid', '@page :first'] as $css) {
            $this->assertStringContainsString($css, $html);
        }
        $this->assertSame(1, substr_count($html, 'class="header facility-header"'));
        $this->assertSame(1, substr_count($html, '<thead>'));
        $this->assertSame(1, substr_count($html, '<tbody>'));
        $this->assertSame(1, substr_count($html, 'class="settlement-ending keep-together"'));
        $this->assertSame(1, substr_count($html, 'class="signature-block keep-together"'));
        $this->assertSame(1, substr_count($html, 'TOTAL HONOR DIBAYAR:'));
        foreach (['Tanggal Pengakuan', 'No. Transaksi', 'Pasien / No. RM', 'Nilai Jasa Konsultasi', 'Honor Dokter',
            'APOTEK SNAPSHOT LAYOUT', 'Alamat snapshot fasilitas', 'Telp: PHONE-SNAPSHOT', 'SIA: SIA-SNAPSHOT',
            'Sumber Pembayaran: Bank', 'Akun Pembayaran: 112 — Bank Snapshot', 'Catatan: CatatanSnapshot'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('position: fixed', $html);
    }

    public function test_multipage_table_repeats_headings_keeps_all_rows_and_places_totals_and_signature_last(): void
    {
        $document = self::document();
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertGreaterThanOrEqual(2, count($pages));
        $this->assertStringStartsWith('%PDF-', $pdf->output());
        $this->assertSame(1, substr_count(implode(' ', $pages), 'APOTEK SNAPSHOT LAYOUT'));
        $this->assertStringContainsString('APOTEK SNAPSHOT LAYOUT', $pages[1]);
        $this->assertSame(1, substr_count(implode(' ', $pages), 'TOTAL HONOR DIBAYAR:'));
        $this->assertSame(1, substr_count(implode(' ', $pages), 'Penerima / Dokter'));
        $last = array_key_last($pages);
        foreach (['Jumlah transaksi honor: 70', 'Total Nilai Jasa Konsultasi: Rp 14.000.000',
            'TOTAL HONOR DIBAYAR: Rp 8.400.000', 'Sumber Pembayaran: Bank', 'Bank Snapshot',
            'CatatanSnapshot', 'Penerima / Dokter', 'Pembayar / Pihak Apotek', 'PayerSnapshot', 'DoctorSnapshot'] as $text) {
            $this->assertStringContainsString($text, $pages[$last]);
        }
        $previousPage = 1;
        foreach ($document['details'] as $detail) {
            $token = $detail->transaction_number_snapshot;
            $this->assertSame(1, substr_count(implode(' ', $pages), $token));
            $page = $this->pageWith($pages, $token);
            $this->assertGreaterThanOrEqual($previousPage, $page);
            $previousPage = $page;
            foreach (['Tanggal Pengakuan', 'No. Transaksi', 'Pasien / No. RM', 'Nilai Jasa Konsultasi',
                'Honor Dokter', $detail->patient_name_snapshot, $detail->patient_no_rm_snapshot, '06/10/2026', 'Rp 120.000'] as $text) {
                $this->assertStringContainsString($text, $pages[$page]);
            }
        }
    }

    public function test_maximum_snapshot_names_wrap_without_splitting_or_losing_detail_rows(): void
    {
        $document = self::document(8);
        foreach ($document['details'] as $detail) {
            $detail->patient_name_snapshot = $detail->patient_name_snapshot.' '.str_repeat('W', 230);
        }
        $before = $document['details']->map->getAttributes()->all();
        [$pdf, $pages] = $this->renderPages($document);
        foreach ($document['details'] as $detail) {
            $page = $this->pageWith($pages, $detail->transaction_number_snapshot);
            $this->assertStringContainsString($detail->patient_no_rm_snapshot, $pages[$page]);
            preg_match_all('/W{2,}/', $pages[$page], $runs);
            $this->assertSame(230 * substr_count($pages[$page], 'TXROW-'), array_sum(array_map('strlen', $runs[0])));
        }
        $this->assertSame($before, $document['details']->map->getAttributes()->all());
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_long_note_can_split_and_signature_still_appears_once_at_end(): void
    {
        $document = self::document(1);
        $document['settlement']->note = str_repeat("Baris catatan pembayaran yang panjang.\n", 150).'CatatanTerakhir';
        [$pdf, $pages] = $this->renderPages($document);
        $this->assertGreaterThanOrEqual(2, count($pages));
        $last = array_key_last($pages);
        $this->assertStringContainsString('CatatanTerakhir', implode(' ', $pages));
        foreach (['Penerima / Dokter', 'Pembayar / Pihak Apotek', 'DoctorSnapshot', 'PayerSnapshot'] as $text) {
            $this->assertStringContainsString($text, $pages[$last]);
        }
        $this->assertSame(150, substr_count(implode(' ', $pages), 'Baris catatan pembayaran yang panjang.'));
        $this->assertSame(1, substr_count(implode(' ', $pages), 'TOTAL HONOR DIBAYAR:'));
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }

    public function test_continuation_callback_uses_only_event_snapshots_and_numbers_pages(): void
    {
        $document = self::document();
        $pdf = app(DoctorHonorSettlementPdfLayout::class)->render($document);
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $canvas = \Mockery::mock(Canvas::class);
        $canvas->shouldReceive('get_width')->andReturn(595.28);
        $drawn = [];
        $canvas->shouldReceive('text')->andReturnUsing(function (...$args) use (&$drawn) { $drawn[] = $args[2]; });
        $metrics = $pdf->getDomPDF()->getFontMetrics();
        $callback(1, 3, $canvas, $metrics);
        $this->assertSame([], $drawn);
        $callback(2, 3, $canvas, $metrics);
        $this->assertSame(['BUKTI PEMBAYARAN HONOR DOKTER', 'Halaman 2 dari 3',
            'Referensi: HF-SYNTHETIC-LAYOUT', 'Dokter: DoctorSnapshot'], $drawn);
        $this->assertStringNotContainsString('APOTEK SNAPSHOT LAYOUT', implode(' ', $drawn));
    }

    private function renderPages(array $document): array
    {
        $pdf = app(DoctorHonorSettlementPdfLayout::class)->render($document);
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pages = [];
        $pdf->setCallbacks([
            ['event' => 'end_document', 'f' => $callback],
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas) use (&$pages) {
                if ($frame->get_node() instanceof \DOMText && trim($frame->get_node()->nodeValue) !== '') {
                    $page = $canvas->get_page_number();
                    $pages[$page] = ($pages[$page] ?? '').$frame->get_node()->nodeValue.' ';
                    $position = $frame->get_position();
                    $this->assertGreaterThanOrEqual(0, $position['y']);
                    $this->assertLessThanOrEqual($canvas->get_height() - 20, $position['y'] + $frame->get_margin_height());
                }
            }],
        ]);
        $pdf->render();
        $pages = array_map(fn ($text) => preg_replace('/\s+/u', ' ', $text), $pages);

        return [$pdf, $pages];
    }

    private function pageWith(array $pages, string $token): int
    {
        foreach ($pages as $page => $text) {
            if (str_contains($text, $token)) {
                return $page;
            }
        }
        $this->fail('Missing row '.$token);
    }

    /** Unsaved synthetic models only: no database records or live settings. */
    public static function document(int $count = 70): array
    {
        $settlement = new DoctorFeeSettlement([
            'settlement_reference' => 'HF-SYNTHETIC-LAYOUT', 'doctor_name_snapshot' => 'DoctorSnapshot',
            'facility_name_snapshot' => 'APOTEK SNAPSHOT LAYOUT', 'facility_address_snapshot' => 'Alamat snapshot fasilitas',
            'facility_phone_snapshot' => 'PHONE-SNAPSHOT', 'facility_sia_snapshot' => 'SIA-SNAPSHOT',
            'paid_at' => '2026-10-18 10:30:00', 'payment_source' => 'bank', 'payment_account_code' => '112',
            'payment_account_name_snapshot' => 'Bank Snapshot', 'note' => 'CatatanSnapshot', 'payer_name_snapshot' => 'PayerSnapshot',
        ]);
        $details = collect();
        for ($index = 1; $index <= $count; $index++) {
            $suffix = str_pad((string) $index, 3, '0', STR_PAD_LEFT);
            $details->push(new DoctorFeeSettlementDetail([
                'recognition_date' => '2026-10-06', 'transaction_number_snapshot' => 'TXROW-'.$suffix,
                'patient_name_snapshot' => 'PatientSnapshot'.$suffix, 'patient_no_rm_snapshot' => 'RMROW-'.$suffix,
                'consultation_gross_snapshot' => 200000, 'entitlement_amount' => 120000,
            ]));
        }

        return ['settlement' => $settlement, 'details' => $details, 'eventCount' => $count,
            'consultationGross' => $details->sum('consultation_gross_snapshot'), 'honorTotal' => $details->sum('entitlement_amount'),
            'periodLabel' => 'Oktober 2026', 'repeatedPayment' => false];
    }
}
