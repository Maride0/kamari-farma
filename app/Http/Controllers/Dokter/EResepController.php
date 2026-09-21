<?php

namespace App\Http\Controllers\Dokter;

use App\Http\Controllers\Controller;
use App\Http\Requests\EResepUpdateRequest;
use App\Models\Dokter;
use App\Models\EResep;
use App\Services\EResepService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class EResepController extends Controller
{
    public function show(EResep $eresep): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        $eresep->load('rme', 'items.item');
        if (! $eresep->rme || ! $eresep->rme->id_dokter || $eresep->rme->id_dokter !== $dokter->id_dokter) {
            return response()->json(['message' => 'e-Resep bukan milik dokter ini.'], 403);
        }

        return response()->json([
            'data' => $this->transformEResep($eresep),
        ]);
    }

    public function update(EResepUpdateRequest $request, EResep $eresep, EResepService $service): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        $payload = $request->validated();
        $header = [
            'tgl_eresep' => $payload['tgl_eresep'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
        ];
        $items = $payload['items'] ?? null;

        try {
            $updated = $service->updateDraft($eresep, $dokter, $header, $items);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $updated->load('items.item', 'rme');

        return response()->json([
            'data' => $this->transformEResep($updated),
        ]);
    }

    public function finalize(EResepUpdateRequest $request, EResep $eresep, EResepService $service): JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            return response()->json(['message' => 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.'], 403);
        }

        $payload = $request->validated();
        $header = [
            'tgl_eresep' => $payload['tgl_eresep'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
        ];
        $items = $payload['items'] ?? null;

        try {
            $service->updateDraft($eresep, $dokter, $header, $items);
            $updated = $service->finalize($eresep, $dokter);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $updated->load('items.item', 'rme');

        return response()->json([
            'data' => $this->transformEResep($updated),
        ]);
    }

    private function transformEResep(EResep $eresep): array
    {
        return [
            'id_eresep' => $eresep->id_eresep,
            'id_rme' => $eresep->id_rme,
            'tgl_eresep' => $eresep->tgl_eresep,
            'catatan' => $eresep->catatan,
            'status_eresep' => $eresep->status_eresep,
            'items' => $eresep->items->map(function ($item) {
                return [
                    'id_item' => $item->id_item,
                    'nama_item' => $item->nama_item_snapshot ?? $item->item?->nama_item,
                    'satuan' => $item->satuan_snapshot ?: $item->item?->prescriptionUnitCode(),
                    'qty' => $item->qty,
                    'dosis' => $item->dosis,
                    'aturan_pakai' => $item->aturan_pakai,
                    'catatan_item' => $item->catatan_item,
                ];
            })->values(),
        ];
    }

    private function currentDokter(): ?Dokter
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        return $user->dokter;
    }
}
