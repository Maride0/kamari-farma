<?php

namespace App\Services;

use Barryvdh\DomPDF\PDF;
use Dompdf\Canvas;
use Dompdf\FontMetrics;

class PrescriptionPdfLayout
{
    /** Layout only: all document values have already passed the clinical presenter. */
    public function render(array $document): PDF
    {
        $pdf = app('dompdf.wrapper')->loadView('dokter.ui.eresep_pdf', $document)->setPaper('A4', 'portrait');
        $pdf->setCallbacks([[
            'event' => 'end_document',
            'f' => function (int $page, int $pages, Canvas $canvas, FontMetrics $metrics) use ($document): void {
                if ($page === 1) {
                    return;
                }

                // Draw only in the continuation pages' reserved top margin (points).
                $left = 20 * 72 / 25.4;
                $width = $canvas->get_width() - 2 * $left;
                $font = $metrics->getFont('DejaVu Sans', 'normal');
                $color = [0.3, 0.3, 0.3];
                $indicator = "Halaman {$page} dari {$pages}";
                $canvas->text($left, 20, 'RESEP — '.$document['number'], $font, 8, $color);
                $canvas->text($canvas->get_width() - $left - $metrics->getTextWidth($indicator, $font, 8), 20, $indicator, $font, 8, $color);

                // Character wrapping also handles long unbroken names without clipping.
                $line = '';
                $y = 32;
                foreach (preg_split('//u', preg_replace('/\s+/u', ' ', $document['patient']['name']), -1, PREG_SPLIT_NO_EMPTY) as $character) {
                    if ($metrics->getTextWidth($line.$character, $font, 8) > $width && $line !== '') {
                        $canvas->text($left, $y, rtrim($line), $font, 8, $color);
                        $line = '';
                        $y += 10;
                    }
                    $line .= $character;
                }
                $canvas->text($left, $y, $line, $font, 8, $color);
            },
        ]]);

        return $pdf;
    }
}
