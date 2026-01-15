<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Http\Requests\RmeDraftRequest;
use App\Http\Requests\RmeFinalizeRequest;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Icd10Code;
use App\Models\Rme;
use App\Services\RmeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use RuntimeException;

class RmePageController extends Controller
{
    public function show(Rme $rme, RmeService $service): View|RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            abort(403, 'RME bukan milik dokter ini.');
        }

        if ($rme->status_rme === 'draft' && (! $rme->id_dokter || $rme->id_dokter === $dokter->id_dokter)) {
            try {
                $rme = $service->claim($rme, $dokter);
            } catch (RuntimeException $e) {
                return redirect()
                    ->route('dokter.ui.antrian')
                    ->with('error', 'RME sudah diklaim dokter lain.');
            }
        }

        $rme->load('pasien', 'eResep', 'dokter.user');
        $icd10Codes = Icd10Code::orderBy('code')->get();

        return view('dokter.ui.rme_show', [
            'rme' => $rme,
            'dokter' => $dokter,
            'icd10Options' => $icd10Codes,
        ]);
    }

    public function claim(Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        try {
            $service->claim($rme, $dokter);
        } catch (RuntimeException $e) {
            return back()->withErrors(['claim' => $e->getMessage()]);
        }

        return back()->with('success', 'RME berhasil diklaim.');
    }

    public function update(RmeDraftRequest $request, Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        $payload = $request->validated();
        $icd10IdProvided = array_key_exists('icd10_code_id', $payload);
        $icd10 = null;

        if ($icd10IdProvided && $payload['icd10_code_id']) {
            $icd10 = Icd10Code::find($payload['icd10_code_id']);
            if ($icd10) {
                $payload['diagnosis'] = $icd10->code.' - '.$icd10->name;
                $payload['icd10_code_id'] = $icd10->id;
            }
        } elseif ($icd10IdProvided) {
            $payload['icd10_code_id'] = null;
            $payload['diagnosis'] = null;
        }

        try {
            $service->updateDraft($rme, $dokter, $payload);
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['rme' => $e->getMessage()]);
        }

        return back()->with('success', 'RME tersimpan.');
    }

    public function finalize(RmeFinalizeRequest $request, Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        $payload = $request->validated();
        $icd10IdProvided = array_key_exists('icd10_code_id', $payload);
        $icd10 = null;

        if ($icd10IdProvided && $payload['icd10_code_id']) {
            $icd10 = Icd10Code::find($payload['icd10_code_id']);
            if ($icd10) {
                $payload['diagnosis'] = $icd10->code.' - '.$icd10->name;
                $payload['icd10_code_id'] = $icd10->id;
            }
        } elseif ($icd10IdProvided) {
            $payload['icd10_code_id'] = null;
            $payload['diagnosis'] = null;
        }

        try {
            $service->updateDraft($rme, $dokter, $payload);
            $service->finalize($rme, $dokter);
        } catch (RuntimeException $e) {
            return back()->withErrors(['rme' => $e->getMessage()]);
        }

        return back()->with('success', 'RME difinalkan.');
    }

    public function createEResep(Rme $rme): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            return back()->withErrors(['eresep' => 'RME bukan milik dokter ini.']);
        }

        if (! Schema::hasColumn('e_reseps', 'source')) {
            return back()->withErrors(['eresep' => 'Kolom source belum tersedia. Jalankan migrasi e-Resep terbaru.']);
        }

        $eresep = DB::transaction(function () use ($rme) {
            $existing = EResep::where('id_rme', $rme->id_rme)->first();
            if ($existing) {
                return $existing->refresh();
            }

            $eresep = new EResep([
                'id_eresep' => $this->generateId('ERSP'),
                'id_rme' => $rme->id_rme,
                'tgl_eresep' => now()->toDateString(),
                'status_eresep' => 'draft',
                'source' => 'internal',
            ]);
            $eresep->save();

            return $eresep->refresh();
        });

        return redirect()
            ->route('dokter.ui.eresep.show', $eresep)
            ->with('success', 'e-Resep dibuat.');
    }

    public function cancel(Rme $rme): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            return back()->withErrors(['rme' => 'RME bukan milik dokter ini.']);
        }

        if ($rme->status_rme !== 'draft') {
            return back()->withErrors(['rme' => 'RME hanya bisa dibatalkan saat status DRAFT.']);
        }

        if ($rme->eResep()->exists()) {
            return back()->withErrors(['rme' => 'RME sudah memiliki e-Resep, tidak bisa dibatalkan.']);
        }

        $rme->delete();

        return redirect()
            ->route('dokter.ui.rme.index')
            ->with('success', 'Rekam medis berhasil dibatalkan.');
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }

    private function currentDokter(): ?Dokter
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        return Dokter::where('user_id', $user->id)->first();
    }
}
