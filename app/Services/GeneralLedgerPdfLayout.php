<?php

namespace App\Services;

use Barryvdh\DomPDF\PDF;
use Carbon\Carbon;
use Dompdf\Canvas;
use Dompdf\FontMetrics;

class GeneralLedgerPdfLayout
{
    /** Pure presentation of the Admin ledger payload, including its precomputed balances. */
    public function render(array $document): PDF
    {
        $pdf = app('dompdf.wrapper')->setPaper('A4', 'portrait');
        $allAccounts = array_key_exists('sections', $document);
        $account = $allAccounts ? 'Semua Akun' : $document['selectedCoa']->kode_akun.' — '.$document['selectedCoa']->nama_akun;
        $period = $this->formatDate($document['filters']['from'] ?? null).' s/d '.$this->formatDate($document['filters']['to'] ?? null);
        $printedAt = Carbon::now()->format('d/m/Y H:i');
        $document['accountLabel'] = $account;
        $document['periodLabel'] = $period;
        $metrics = $pdf->getDomPDF()->getFontMetrics();
        $document['cellParts'] = fn ($text, $fraction) => $this->cellParts((string) $text, $fraction, $metrics);
        $document['allAccounts'] = $allAccounts;
        $document['ledgerSections'] = array_map(function ($section) {
            $section['accountLabel'] = $section['selectedCoa']->kode_akun.' — '.$section['selectedCoa']->nama_akun;

            return $section;
        }, $allAccounts ? $document['sections'] : [$document]);
        $pdf->loadView('admin.laporan.buku-besar-pdf', $document);
        $pdf->setCallbacks([[
            'event' => 'end_document',
            'f' => function (int $page, int $pages, Canvas $canvas, FontMetrics $metrics) use ($account, $period, $printedAt): void {
                $left = 12 * 72 / 25.4;
                $font = $metrics->getFont('DejaVu Sans', 'normal');
                $indicator = "Halaman {$page} dari {$pages}";
                $color = [0.3, 0.3, 0.3];
                if ($page > 1) {
                    $canvas->text($left, 20, 'BUKU BESAR', $font, 8, $color);
                    $line = '';
                    $y = 33;
                    foreach (preg_split('//u', preg_replace('/\s+/u', ' ', 'Akun: '.$account), -1, PREG_SPLIT_NO_EMPTY) as $character) {
                        if ($metrics->getTextWidth($line.$character, $font, 7.5) > $canvas->get_width() - 2 * $left && $line !== '') {
                            $canvas->text($left, $y, rtrim($line), $font, 7.5, $color);
                            $line = '';
                            $y += 10;
                        }
                        $line .= $character;
                    }
                    $canvas->text($left, $y, $line, $font, 7.5, $color);
                    $canvas->text($left, $y + 13, 'Periode: '.$period, $font, 8, $color);
                }
                $canvas->text($left, $canvas->get_height() - 30, 'Dicetak pada: '.$printedAt, $font, 8, $color);
                $canvas->text($canvas->get_width() - $left - $metrics->getTextWidth($indicator, $font, 8), $canvas->get_height() - 30, $indicator, $font, 8, $color);
            },
        ]]);

        return $pdf;
    }

    /** Bound physical cell height for Dompdf; retain every character and render monetary values once. */
    private function cellParts(string $text, float $fraction, FontMetrics $metrics): array
    {
        $font = $metrics->getFont('DejaVu Sans', 'normal');
        $width = (595.28 - 24 * 72 / 25.4) * $fraction - 15;
        $bodyHeight = 841.89 - (32 + 18) * 72 / 25.4;
        $maxLines = (int) floor(($bodyHeight - 100) / (4 * 9 * 1.4));
        $parts = [];
        $part = '';
        $line = '';
        $lines = 1;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $character) {
            if ($metrics->getTextWidth($line.$character, $font, 9) > $width && $line !== '') {
                $line = '';
                if (++$lines > $maxLines) {
                    $parts[] = $part;
                    $part = '';
                    $lines = 1;
                }
            }
            $line .= $character;
            $part .= $character;
        }
        $parts[] = $part;

        return $parts;
    }

    private function formatDate(?string $value): string
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '-';
    }
}
