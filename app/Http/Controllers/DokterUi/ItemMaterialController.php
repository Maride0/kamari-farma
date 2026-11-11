<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ItemMaterialController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));

        $items = Item::query()
            ->where('is_active', true)
            ->where('tipe_item', 'lainnya')
            ->where('id_item', 'not like', 'JSA%')
            ->when($query !== '', fn ($builder) => $builder->where('nama_item', 'like', '%'.$query.'%'))
            ->orderBy('nama_item')
            ->limit(50)
            ->with('itemUnits.satuan')
            ->get(['id_item', 'nama_item'])
            ->map(function (Item $item) {
                $unit = $item->materialUnitCode();

                if ($unit === null) {
                    return null;
                }

                return [
                    'id_item' => $item->id_item,
                    'nama_item' => $item->nama_item,
                    'satuan' => $unit,
                ];
            })
            ->filter()
            ->values();

        return response()->json($items);
    }
}
