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
            ->whereIn('tipe_item', ['obat', 'lainnya'])
            ->when($query !== '', fn ($builder) => $builder->where('nama_item', 'like', '%'.$query.'%'))
            ->orderBy('nama_item')
            ->limit(50)
            ->get(['id_item', 'nama_item'])
            ->map(fn (Item $item) => [
                'id_item' => $item->id_item,
                'nama_item' => $item->nama_item,
            ])
            ->values();

        return response()->json($items);
    }
}
