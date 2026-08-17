<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Http\Requests\EResepUpdateRequest;
use App\Models\Dokter;
use App\Models\EResep;
use App\Services\EResepService;
use Illuminate\Http\RedirectResponse;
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

        $eresep->load('rme.pasien', 'items.item');

        if ($eresep->rme?->id_dokter && $eresep->rme->id_dokter !== $dokter->id_dokter) {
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
            'tgl_eresep' => $payload['tgl_eresep'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
        ];
        $items = $payload['items'] ?? null;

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
            'tgl_eresep' => $payload['tgl_eresep'] ?? null,
            'catatan' => $payload['catatan'] ?? null,
        ];
        $items = $payload['items'] ?? null;

        try {
            $service->updateDraft($eresep, $dokter, $header, $items);
            $service->finalize($eresep, $dokter);
        } catch (RuntimeException $e) {
            return back()->withErrors(['eresep' => $e->getMessage()]);
        }

        return back()->with('success', 'e-Resep difinalkan.');
    }

    public function cancel(string $id_eresep): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $eresep = EResep::with('rme')->whereKey($id_eresep)->first();
        if (! $eresep) {
            return redirect()
                ->route('dokter.ui.eresep.index')
                ->with('error', 'e-Resep sudah dibatalkan atau tidak ditemukan.');
        }

        if ($eresep->rme?->id_dokter && $eresep->rme->id_dokter !== $dokter->id_dokter) {
            abort(403, 'e-Resep bukan milik dokter ini.');
        }

        if (($eresep->status_eresep ?? 'draft') === 'final') {
            return back()->withErrors(['eresep' => 'e-Resep sudah final, tidak bisa dibatalkan.']);
        }

        $rmeId = $eresep->id_rme;
        $eresep->delete();

        $redirect = $rmeId
            ? redirect()->route('dokter.ui.rme.show', $rmeId)
            : redirect()->route('dokter.ui.eresep.index');

        return $redirect->with('success', 'e-Resep berhasil dibatalkan.');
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
