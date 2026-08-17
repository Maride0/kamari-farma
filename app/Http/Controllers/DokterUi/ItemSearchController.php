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
            ->get(['id_item', 'nama_item', 'satuan']);

        return response()->json($items);
    }
}
