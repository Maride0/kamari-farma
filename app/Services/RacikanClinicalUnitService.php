<?php

namespace App\Services;

use App\Models\Item;

class RacikanClinicalUnitService
{
    /** One explicit base unit; never infer strength or packaging from medicine names. */
    public function code(?Item $item): ?string
    {
        if (! $item) {
            return null;
        }
        $item->loadMissing('itemUnits.satuan');
        if ($item->itemUnits->isEmpty()) {
            $code = trim((string) $item->satuan);
        } else {
            $base = $item->itemUnits->filter(fn ($unit) => $unit->factor_to_base === 1);
            if ($base->count() !== 1) {
                return null;
            }
            $code = trim((string) $base->first()->satuan?->kode);
        }

        return $code !== '' && mb_strlen($code) <= 20 ? $code : null;
    }
}
