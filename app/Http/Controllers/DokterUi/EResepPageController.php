<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Http\Requests\EResepUpdateRequest;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepRacikan;
use App\Services\EResepService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class EResepPageController extends Controller
{
    public function show(EResep $eresep): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $eresep->load('rme.pasien', 'items.item.itemUnits.satuan', 'racikans.ingredients.item.itemUnits.satuan');

        if (! $eresep->rme || ! $eresep->rme->id_dokter || $eresep->rme->id_dokter !== $dokter->id_dokter) {
            abort(403, 'e-Resep bukan milik dokter ini.');
        }

        return view('dokter.ui.eresep_show', [
            'eresep' => $eresep,
            'dokter' => $dokter,
        ]);
    }

    public function update(EResepUpdateRequest $request, EResep $eresep, EResepService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $payload = $request->validated();
        $header = [
            'draft_revision' => $payload['draft_revision'] ?? null,
            'tgl_eresep' => $payload['tgl_eresep'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
        ];
        $items = $payload['items'] ?? (! empty($payload['ordinary_items_submitted']) ? [] : null);

        try {
            $service->updateDraft($eresep, $dokter, $header, $items);
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['eresep' => $e->getMessage()]);
        }

        return back()->with('success', 'e-Resep tersimpan.');
    }

    public function finalize(EResepUpdateRequest $request, EResep $eresep, EResepService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $payload = $request->validated();
        $header = [
            'draft_revision' => $payload['draft_revision'] ?? null,
            'tgl_eresep' => $payload['tgl_eresep'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
        ];
        $items = $payload['items'] ?? (! empty($payload['ordinary_items_submitted']) ? [] : null);

        try {
            DB::transaction(function () use ($service, $eresep, $dokter, $header, $items) {
                $service->updateDraft($eresep, $dokter, $header, $items);
                $service->finalize($eresep, $dokter);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['eresep' => $e->getMessage()]);
        }

        return back()->with('success', 'e-Resep difinalkan.');
    }

    public function cancel(string $id_eresep, EResepService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $rmeId = EResep::whereKey($id_eresep)->value('id_rme');

        try {
            $service->deleteDrafts([$id_eresep], $dokter);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['eresep' => $exception->getMessage()]);
        }

        $redirect = $rmeId
            ? redirect()->route('dokter.ui.rme.show', $rmeId)
            : redirect()->route('dokter.ui.eresep.index');

        return $redirect->with('success', 'e-Resep berhasil dibatalkan.');
    }

    public function createRacikan(Request $request, EResep $eresep, EResepService $service): RedirectResponse|JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $payload = $request->validate($this->racikanRules());

        try {
            DB::transaction(function () use ($request, $service, $eresep, $dokter, $payload) {
                $this->savePendingOrdinary($request, $eresep, $dokter, $service);
                $service->createRacikan($eresep, $dokter, $this->racikanHeader($payload), $payload['ingredients']);
            });
        } catch (RuntimeException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            return back()->withInput()->withErrors(['racikan' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Racikan berhasil ditambahkan.']);
        }
        return back()->with('success', 'Racikan berhasil ditambahkan.');
    }

    public function updateRacikan(Request $request, EResep $eresep, EResepRacikan $racikan, EResepService $service): RedirectResponse|JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }
        $this->ensureRacikanBelongsToEresep($racikan, $eresep);

        $payload = $request->validate($this->racikanRules());

        try {
            DB::transaction(function () use ($request, $service, $eresep, $dokter, $racikan, $payload) {
                $this->savePendingOrdinary($request, $eresep, $dokter, $service);
                $service->updateRacikan($racikan, $dokter, $this->racikanHeader($payload), $payload['ingredients']);
            });
        } catch (RuntimeException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            return back()->withInput()->withErrors(['racikan' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Racikan berhasil diperbarui.']);
        }
        return back()->with('success', 'Racikan berhasil diperbarui.');
    }

    public function deleteRacikan(Request $request, EResep $eresep, EResepRacikan $racikan, EResepService $service): RedirectResponse|JsonResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }
        $this->ensureRacikanBelongsToEresep($racikan, $eresep);

        try {
            DB::transaction(function () use ($request, $service, $eresep, $dokter, $racikan) {
                $this->savePendingOrdinary($request, $eresep, $dokter, $service);
                $service->deleteRacikan($racikan, $dokter);
            });
        } catch (RuntimeException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            return back()->withErrors(['racikan' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Racikan berhasil dihapus.']);
        }
        return back()->with('success', 'Racikan berhasil dihapus.');
    }

    /** Only coordinated browser actions submit draft; legacy racikan callers preserve ordinary rows. */
    private function savePendingOrdinary(Request $request, EResep $eresep, Dokter $dokter, EResepService $service): void
    {
        if (! $request->has('draft')) {
            return;
        }
        $envelope = $request->validate(['draft' => ['required', 'array']]);
        $payload = Validator::make($envelope['draft'], (new EResepUpdateRequest)->rules())->validate();
        $items = $payload['items'] ?? (! empty($payload['ordinary_items_submitted']) ? [] : null);
        $service->updateDraft($eresep, $dokter, [
            'draft_revision' => $payload['draft_revision'] ?? null,
            'tgl_eresep' => $payload['tgl_eresep'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
        ], $items);
    }

    private function ensureRacikanBelongsToEresep(EResepRacikan $racikan, EResep $eresep): void
    {
        if ($racikan->id_eresep !== $eresep->id_eresep) {
            abort(404);
        }
    }

    private function racikanRules(): array
    {
        return [
            'nama_racikan' => ['required', 'string', 'max:150'],
            'qty_hasil' => ['required', 'numeric', 'gt:0', 'max:999999999.999'],
            'aturan_pakai' => ['nullable', 'string', 'max:150'],
            'catatan' => ['nullable', 'string', 'max:5000'],
            'ingredients' => ['required', 'array', 'min:1'],
            // Start with a required child so validated array order also retains new rows without IDs.
            'ingredients.*.id_item' => ['required', 'string'],
            'ingredients.*.qty' => ['sometimes', 'numeric', 'gt:0', 'max:999999999.999'],
            'ingredients.*.satuan_snapshot' => ['sometimes', 'string', 'max:20'],
            'ingredients.*.dose_value' => ['sometimes', 'required'],
            'ingredients.*.dose_unit' => ['sometimes', 'required', 'string'],
            'ingredients.*.strength_value_snapshot' => ['prohibited'],
            'ingredients.*.strength_unit_snapshot' => ['prohibited'],
            'ingredients.*.strength_denominator_snapshot' => ['prohibited'],
            'ingredients.*.dosis' => ['nullable', 'string', 'max:50'],
            'ingredients.*.catatan_item' => ['nullable', 'string', 'max:5000'],
            'ingredients.*.ingredient_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    private function racikanHeader(array $payload): array
    {
        return [
            'nama_racikan' => $payload['nama_racikan'],
            'qty_hasil' => $payload['qty_hasil'],
            'satuan_hasil_snapshot' => 'bungkus',
            'aturan_pakai' => $payload['aturan_pakai'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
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
