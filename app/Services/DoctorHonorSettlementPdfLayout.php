<?php

namespace App\Services;

use Barryvdh\DomPDF\PDF;
use Dompdf\Canvas;
use Dompdf\FontMetrics;

class DoctorHonorSettlementPdfLayout
{
    /** Presentation only; the controller supplies the integrity-checked snapshot document. */
    public function render(array $document): PDF
    {
        $settlement = $document['settlement'];
        $pdf = app('dompdf.wrapper')->loadView('admin.laporan.doctor-honor-settlement-pdf', $document)
            ->setPaper('A4', 'portrait');

        // Same end_document callback approach as prescription printing, without prescription dependencies.
        $pdf->setCallbacks([[
            'event' => 'end_document',
            'f' => function (int $page, int $pages, Canvas $canvas, FontMetrics $metrics) use ($settlement): void {
                if ($page === 1) {
                    return;
                }
                $left = 21.0; // Match the Blade's 28px horizontal margins.
                $width = $canvas->get_width() - 2 * $left;
                $font = $metrics->getFont('DejaVu Sans', 'normal');
                $color = [0.3, 0.3, 0.3];
                $indicator = "Halaman {$page} dari {$pages}";
                $canvas->text($left, 14, 'BUKTI PEMBAYARAN HONOR DOKTER', $font, 8, $color);
                $canvas->text($canvas->get_width() - $left - $metrics->getTextWidth($indicator, $font, 8), 14, $indicator, $font, 8, $color);
                $canvas->text($left, 26, 'Referensi: '.$settlement->settlement_reference, $font, 7.5, $color);

                $line = '';
                $y = 38;
                foreach (preg_split('//u', preg_replace('/\s+/u', ' ', 'Dokter: '.$settlement->doctor_name_snapshot), -1, PREG_SPLIT_NO_EMPTY) as $character) {
                    if ($metrics->getTextWidth($line.$character, $font, 7.5) > $width && $line !== '') {
                        $canvas->text($left, $y, rtrim($line), $font, 7.5, $color);
                        $line = '';
                        $y += 10;
                    }
                    $line .= $character;
                }
                $canvas->text($left, $y, $line, $font, 7.5, $color);
            },
        ]]);

        return $pdf;
    }
}
