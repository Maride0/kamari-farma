<?php

namespace App\Services;

/** Report-only projection of the complete historical component classification. */
class RevenueReportCategoryPresenter
{
    private const PRIMARY = [
        'Konsultasi Dokter', 'Tindakan Medis', 'Laboratorium',
        'Obat Siap Pakai', 'Obat Racikan',
    ];

    public function __construct(private TransactionComponentPresenter $components) {}

    public function labels(iterable $details): array
    {
        $labels = $this->components->labels($details);
        $primary = array_values(array_intersect($labels, self::PRIMARY));

        // Without verified primary evidence, retain the original meaningful
        // secondary or uncertain labels; a fee or package never implies medicine.
        return $primary !== [] ? $primary : $labels;
    }

    public function describe(iterable $details): string
    {
        return implode(' · ', $this->labels($details));
    }
}
