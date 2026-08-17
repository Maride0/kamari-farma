<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ItemJasaController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $jenis = strtolower(trim((string) $request->query('jenis', '')));

        $query = Item::query()
            ->where('tipe_item', 'jasa')
            ->where('is_active', true);

        $prefix = match ($jenis) {
            'tindakan' => 'TINDAKAN:',
            'lab' => 'LAB:',
            'imunisasi' => 'IMUNISASI:',
            default => null,
        };

        if ($prefix !== null) {
            $query->where('nama_item', 'like', $prefix.'%');
        }

        $items = $query
            ->orderBy('nama_item')
            ->get(['id_item', 'nama_item', 'harga_default']);

        return response()->json($items);
    }
}
