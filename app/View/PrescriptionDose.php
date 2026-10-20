<?php

namespace App\View;

final class PrescriptionDose
{
    /** Presentation only: never infer strength or units from the current Item master. */
    public static function format(?string $dose, ?string $unit): string
    {
        $dose = trim((string) $dose);
        $unit = trim((string) $unit);
        if ($dose === '') {
            return '-';
        }

        // Only explicit clinical-unit snapshots provide a safe denominator.
        // Package labels, free text and already contextualized doses stay intact.
        if (in_array(mb_strtolower($unit), ['tablet', 'kaplet', 'kapsul', 'ml'], true) && preg_match('/^(\d+(?:[.,]\d+)?)\s*(mg|mcg|µg|g|ml|iu)$/iu', $dose, $matches)) {
            return $matches[1].' '.mb_strtolower($matches[2]).'/'.mb_strtolower($unit);
        }

        return $dose;
    }
}
