<?php

namespace App\Services;

use Barryvdh\DomPDF\PDF;
use Dompdf\Canvas;
use Dompdf\FontMetrics;

class SalesReportPdfLayout
{
    /** Presentation only: the controllers supply the complete, unchanged report payload. */
    public function render(string $view, array $document): PDF
    {
        $pdf = app('dompdf.wrapper')->setPaper('A4', 'portrait')->loadView($view, $document);
        $period = $document['periodLabel'];
        $filters = $document['filters'] ?? [];
        $context = [];
        if (in_array($filters['method'] ?? null, ['cash', 'qris'], true)) {
            $context[] = 'Metode: '.strtoupper($filters['method']);
        }
        $pdf->setCallbacks([[
            'event' => 'end_document',
            'f' => function (int $page, int $pages, Canvas $canvas, FontMetrics $metrics) use ($period, $context): void {
                $left = 12 * 72 / 25.4;
                $font = $metrics->getFont('DejaVu Sans', 'normal');
                $color = [0.3, 0.3, 0.3];
                $indicator = "Halaman {$page} dari {$pages}";
                if ($page > 1) {
                    $canvas->text($left, 20, 'LAPORAN PENDAPATAN', $font, 8, $color);
                    $canvas->text($left, 33, 'Periode Pembayaran: '.$period, $font, 8, $color);
                    if ($context !== []) {
                        $canvas->text($left, 46, implode(' | ', $context), $font, 8, $color);
                    }
                }
                $y = $page > 1 ? 20 : $canvas->get_height() - 30;
                $canvas->text($canvas->get_width() - $left - $metrics->getTextWidth($indicator, $font, 8), $y, $indicator, $font, 8, $color);
            },
        ]]);

        return $pdf;
    }
}
