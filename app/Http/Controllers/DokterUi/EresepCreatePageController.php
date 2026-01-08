<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Pasien;
use App\Models\Rme;
use App\Services\RmeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

class EresepCreatePageController extends Controller
{
    public function create(Request $request): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        $pasienId = trim((string) $request->get('pasien_id', ''));
        $pasien = null;
        $patientNotFound = false;
        $activeRmes = collect();

        if ($pasienId !== '') {
            $pasien = Pasien::whereKey($pasienId)->first();
            if (! $pasien) {
                $patientNotFound = true;
            }
        }

        if ($pasien) {
            $activeRmes = Rme::query()
                ->with(['dokter.user'])
                ->where('id_pasien', $pasien->id_pasien)
                ->whereIn('status_rme', ['draft', 'claimed'])
                ->orderByDesc('updated_at')
                ->get();
        }

        return view('dokter.ui.eresep_create', [
            'dokter' => $dokter,
            'pasien' => $pasien,
            'pasienId' => $pasienId,
            'patientNotFound' => $patientNotFound,
            'activeRmes' => $activeRmes,
        ]);
    }

    public function storeFromRme(Request $request, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        $payload = $request->validate([
            'id_rme' => ['required', 'string'],
        ]);

        $rme = Rme::whereKey($payload['id_rme'])->first();
        if (! $rme) {
            return back()->withErrors(['rme' => 'RME tidak ditemukan.']);
        }

        if (! in_array($rme->status_rme, ['draft', 'claimed'], true)) {
            return back()->withErrors(['rme' => 'RME tidak aktif, pilih RME draft/claimed.']);
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            return back()->withErrors(['rme' => 'RME sudah diklaim dokter lain.']);
        }

        if (! Schema::hasColumn('e_reseps', 'source')) {
            return back()->withErrors(['eresep' => 'Kolom source belum tersedia. Jalankan migrasi e-Resep terbaru.']);
        }

        if (! $rme->id_dokter) {
            try {
                $rme = $service->claim($rme, $dokter);
            } catch (RuntimeException $e) {
                return back()->withErrors(['rme' => $e->getMessage()]);
            }
        }

        $eresep = $this->createOrGetInternalDraft($rme);

        return redirect()
            ->route('dokter.ui.eresep.show', $eresep)
            ->with('success', 'e-Resep internal siap digunakan.');
    }

    public function storeFromPasien(Request $request): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Dokter tidak ditemukan.');
        }

        $payload = $request->validate([
            'pasien_id' => ['required', 'string'],
        ]);

        $pasien = Pasien::whereKey($payload['pasien_id'])->first();
        if (! $pasien) {
            return back()->withErrors(['pasien' => 'Pasien tidak ditemukan.']);
        }

        if (! Schema::hasColumn('e_reseps', 'source')) {
            return back()->withErrors(['eresep' => 'Kolom source belum tersedia. Jalankan migrasi e-Resep terbaru.']);
        }

        $rme = new Rme([
            'id_rme' => $this->generateId('RME'),
            'id_pasien' => $pasien->id_pasien,
            'id_dokter' => $dokter->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => 'draft',
        ]);
        $rme->save();

        $eresep = $this->createOrGetInternalDraft($rme);

        return redirect()
            ->route('dokter.ui.eresep.show', $eresep)
            ->with('success', 'RME baru dibuat dan e-Resep internal siap digunakan.');
    }

    private function createOrGetInternalDraft(Rme $rme): EResep
    {
        return DB::transaction(function () use ($rme) {
            $existing = EResep::where('id_rme', $rme->id_rme)
                ->where('source', 'internal')
                ->where('status_eresep', 'draft')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing->refresh();
            }

            $eresep = new EResep([
                'id_eresep' => $this->generateId('ERSP'),
                'id_rme' => $rme->id_rme,
                'id_pasien' => $rme->id_pasien,
                'tgl_eresep' => now()->toDateString(),
                'status_eresep' => 'draft',
                'source' => 'internal',
            ]);
            $eresep->save();

            return $eresep->refresh();
        });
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
