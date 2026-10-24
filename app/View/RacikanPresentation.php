<?php

namespace App\View;

use App\Models\EResepRacikanIngredient;
use App\Services\RacikanDoseCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Display strings only. Never use these localized values as calculation inputs. */
class RacikanPresentation
{
    public static function number(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return '';
        }
        try {
            $decimal = BigDecimal::of($raw);
        } catch (\Throwable) {
            return $raw;
        }
        $rounded = $decimal->toScale(2, RoundingMode::HALF_UP);
        if ($decimal->isGreaterThan(0) && $rounded->isZero()) {
            return '<0,01';
        }

        return str_replace('.', ',', (string) $rounded->stripTrailingZeros());
    }

    /** Exact, non-localized value for number inputs; presentation must not round saved operands. */
    public static function input(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($value === null || $raw === '') {
            return '';
        }
        try {
            return (string) BigDecimal::of($raw)->stripTrailingZeros();
        } catch (\Throwable) {
            return $raw;
        }
    }

    public static function structured(EResepRacikanIngredient $ingredient): ?array
    {
        if (! $ingredient->isStructuredDose()) {
            return null;
        }
        $calculator = app(RacikanDoseCalculator::class);
        $calculator->validateSnapshot($ingredient);
        $group = $ingredient->racikan;
        $unit = $ingredient->strength_denominator_snapshot;
        $batch = $calculator->batch($ingredient->dose_value, $ingredient->strength_value_snapshot, $group->qty_hasil)
            ->toScale(RacikanDoseCalculator::BATCH_DISPLAY_SCALE, RoundingMode::HALF_UP);

        return [
            'dose' => self::number($ingredient->dose_value).' mg',
            'strength' => self::number($ingredient->strength_value_snapshot).' mg/'.$unit,
            'equivalent' => self::number($ingredient->qty).' '.$unit,
            'batch' => self::number((string) $batch).' '.$unit,
            'output' => self::number($group->qty_hasil),
            'output_unit' => $group->satuan_hasil_snapshot,
        ];
    }
}
