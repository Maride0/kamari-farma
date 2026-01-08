<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Pasien;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PasienSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        if ($query === '') {
            return response()->json([]);
        }

        $pasiens = Pasien::query()
            ->where('nama_pasien', 'like', '%'.$query.'%')
            ->orWhere('no_rm', 'like', '%'.$query.'%')
            ->orderBy('nama_pasien')
            ->limit(10)
            ->get(['id_pasien', 'nama_pasien', 'no_rm']);

        return response()->json($pasiens);
    }
}
