<?php

namespace App\Services;

use App\Models\EResepRacikanIngredient;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use RuntimeException;

/** Exact operands are authoritative. The twelve-place qty is only a display cache. */
class RacikanDoseCalculator
{
    // Six-place dose / six-place strength × three-place output can be below 1e-12.
    public const BATCH_DISPLAY_SCALE = 18;

    public function positiveDose(mixed $value): string
    {
        if ((! is_string($value) && ! is_int($value))
            || ! preg_match('/^\d{1,6}(?:\.\d{1,6})?$/D', (string) $value)
            || BigDecimal::of((string) $value)->isLessThanOrEqualTo(0)) {
            throw new RuntimeException('Dosis harus positif, maksimal 999999.999999 dan 6 angka desimal.');
        }

        return (string) BigDecimal::of((string) $value)->toScale(6);
    }

    public function perOutput(string $dose, string $strength): BigRational
    {
        $this->positiveDose($dose);
        $this->positiveDose($strength);

        return BigRational::of($dose)->dividedBy($strength)->simplified();
    }

    public function cache(string $dose, string $strength): string
    {
        return (string) $this->perOutput($dose, $strength)->toScale(12, RoundingMode::HALF_UP);
    }

    public function batch(string $dose, string $strength, string $output): BigRational
    {
        if (BigDecimal::of($output)->isLessThanOrEqualTo(0)) throw new RuntimeException('Jumlah hasil racikan harus positif.');

        return $this->perOutput($dose, $strength)->multipliedBy($output)->simplified();
    }

    public function billed(string $dose, string $strength, string $output): int
    {
        $whole = $this->batch($dose, $strength, $output)->toScale(0, RoundingMode::CEILING);
        if ($whole->isGreaterThan(2147483647)) throw new RuntimeException('Jumlah penjualan racikan melebihi batas.');

        return $whole->toInt();
    }

    public function validateSnapshot(EResepRacikanIngredient $row): void
    {
        if ($row->isLegacyManual()) return;
        if (! $row->isStructuredDose()
            || $row->dose_unit !== 'MG' || $row->strength_unit_snapshot !== 'MG'
            || ! in_array($row->strength_denominator_snapshot, MedicineStrengthService::DENOMINATORS, true)
            || $row->satuan_snapshot !== $row->strength_denominator_snapshot) {
            throw new RuntimeException('Snapshot dosis bahan racikan harus lengkap dan konsisten.');
        }
        $expected = $this->cache($row->dose_value, $row->strength_value_snapshot);
        if (! BigDecimal::of($row->qty)->isEqualTo($expected)) throw new RuntimeException('Jumlah setara bahan racikan tidak sesuai snapshot dosis.');
    }
}
