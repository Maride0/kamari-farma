<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class ItemSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        if ($query === '') {
            return response()->json([]);
        }

        $items = Item::query()
            ->where('tipe_item', 'obat')
            ->when(
                Schema::hasColumn('items', 'is_active'),
                fn ($query) => $query->where('is_active', true)
            )
            ->where('nama_item', 'like', '%'.$query.'%')
            ->orderBy('nama_item')
            ->limit(10)
            ->with('itemUnits.satuan')
            ->get(['id_item', 'nama_item', 'satuan'])
            ->map(fn (Item $item) => [
                'id_item' => $item->id_item,
                'nama_item' => $item->nama_item,
                'satuan' => $item->prescriptionUnitCode(),
                'racikan_unit' => app(\App\Services\RacikanClinicalUnitService::class)->code($item),
            ])
            ->values();

        return response()->json($items);
    }
}
