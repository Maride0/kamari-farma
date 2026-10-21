<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Services\MedicineStrengthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RacikanItemSearchController extends Controller
{
    public function __invoke(Request $request, MedicineStrengthService $strength): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        if ($query === '') return response()->json([]);
        $results = [];
        // Stream candidates in stable order; invalid master rows never occupy a result slot.
        foreach (Item::where('tipe_item', 'obat')->where('is_active', true)
            ->where('dose_calculation_enabled', true)->where('nama_item', 'like', '%'.$query.'%')
            ->orderBy('nama_item')->orderBy('id_item')->lazy(50) as $item) {
            if (! $strength->eligible($item)) continue;
            $results[] = [
                'id_item' => $item->id_item, 'nama_item' => $item->nama_item,
                'strength_value' => $item->strength_value, 'strength_unit' => $item->strength_unit,
                'denominator' => $item->strength_denominator_unit, 'strength_label' => $strength->format($item),
            ];
            if (count($results) === 10) break;
        }

        return response()->json($results);
    }
}
