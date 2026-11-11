<?php

namespace App\Services;

use Barryvdh\DomPDF\PDF;
use Carbon\Carbon;
use Dompdf\Canvas;
use Dompdf\FontMetrics;

class GeneralJournalPdfLayout
{
    /** Receives the existing report payload; never selects, sorts or changes journal data. */
    public function render(string $view, array $document): PDF
    {
        $pdf = app('dompdf.wrapper')->setPaper('A4', 'portrait');
        $filters = $document['filters'];
        $period = $this->periodLabel($filters['from'] ?? null, $filters['to'] ?? null);
        $type = $filters['ref_type'] ?? null;
        $types = ['sales' => 'Penjualan', 'payment' => 'Penjualan', 'revenue' => 'Pengakuan Penjualan',
            'qris_payout' => 'Pencairan QRIS ke Bank', 'doctor_fee_settlement' => 'Pembayaran Honor Dokter',
            'doctor_fee' => 'Pembayaran Jasa Dokter per Transaksi'];
        $printedAt = Carbon::now()->format('d/m/Y H:i');
        $metrics = $pdf->getDomPDF()->getFontMetrics();
        $document['descriptionParts'] = fn ($description, $fraction = 0.24) => $this->descriptionParts((string) $description, $metrics, $fraction);
        // Fit the complete currency string, including signs and decimals. Use
        // bold metrics so the grand total fits the same fixed-width column.
        $document['amountFontSize'] = static function (string $amount) use ($metrics): float {
            $font = $metrics->getFont('DejaVu Sans', 'bold');
            $available = (595.28 - 24 * 72 / 25.4 - 12) * 0.14 - 12;
            $width = $metrics->getTextWidth($amount, $font, 8.5);

            return $width > $available ? floor(8.5 * $available / $width * 100) / 100 : 8.5;
        };
        $pdf->loadView($view, $document);
        // Same supported callback pattern as other PDFs; no embedded PHP execution needed.
        $pdf->setCallbacks([[
            'event' => 'end_document',
            'f' => function (int $page, int $pages, Canvas $canvas, FontMetrics $metrics) use ($period, $type, $types, $printedAt): void {
                $left = 12 * 72 / 25.4;
                $font = $metrics->getFont('DejaVu Sans', 'normal');
                $color = [0.3, 0.3, 0.3];
                $indicator = "Halaman {$page} dari {$pages}";
                if ($page > 1) {
                    $canvas->text($left, 20, 'JURNAL UMUM', $font, 8, $color);
                    $canvas->text($left, 33, 'Periode: '.$period, $font, 8, $color);
                    if ($type) {
                        $canvas->text($left, 46, 'Jenis: '.($types[$type] ?? $type), $font, 8, $color);
                    }
                }
                $canvas->text($left, $canvas->get_height() - 30, 'Dicetak pada: '.$printedAt, $font, 8, $color);
                $canvas->text($canvas->get_width() - $left - $metrics->getTextWidth($indicator, $font, 8), $canvas->get_height() - 30, $indicator, $font, 8, $color);
            },
        ]]);

        return $pdf;
    }

    /**
     * Dompdf cannot split a table cell. Only exceptionally tall descriptions are
     * continued in additional physical rows; amounts and logical entry order stay unchanged.
     */
    private function descriptionParts(string $description, FontMetrics $metrics, float $fraction): array
    {
        $font = $metrics->getFont('DejaVu Sans', 'normal');
        $tableWidth = 595.28 - 24 * 72 / 25.4;
        $width = $tableWidth * $fraction - 15;
        $bodyHeight = 841.89 - (32 + 18) * 72 / 25.4;
        // Leave space for account labels, repeated column headings and row padding.
        $maxLines = (int) floor(($bodyHeight - 140) / (2 * 9 * 1.4));
        $parts = [];
        $part = '';
        $line = '';
        $lines = 1;
        foreach (preg_split('//u', $description, -1, PREG_SPLIT_NO_EMPTY) as $character) {
            if ($metrics->getTextWidth($line.$character, $font, 9) > $width && $line !== '') {
                $line = '';
                $lines++;
                if ($lines > $maxLines) {
                    $parts[] = $part;
                    $part = '';
                    $lines = 1;
                }
            }
            $part .= $character;
            $line .= $character;
        }
        $parts[] = $part;

        return $parts;
    }

    private function formatDate(?string $value): string
    {
        if (! $value) {
            return '-';
        }
        try {
            return Carbon::parse($value)->format('d/m/Y');
        } catch (\Throwable) {
            return $value;
        }
    }

    private function periodLabel(?string $from, ?string $to): string
    {
        if (! $from && ! $to) {
            return 'Semua tanggal';
        }
        if (! $from) {
            return 'Sampai '.$this->formatDate($to);
        }
        if (! $to) {
            return 'Sejak '.$this->formatDate($from);
        }

        return $this->formatDate($from).' s/d '.$this->formatDate($to);
    }
}
