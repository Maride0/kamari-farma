<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\EResep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class EresepIndexPageController extends Controller
{
    public function index(Request $request): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $query = EResep::query()
            ->with(['pasien', 'rme'])
            ->orderByDesc('created_at');

        $query->whereHas('rme', function ($builder) use ($dokter) {
            $builder->where('id_dokter', $dokter->id_dokter);
        });

        $keyword = trim((string) $request->get('q', ''));
        if ($keyword !== '') {
            $query->where(function ($builder) use ($keyword) {
                $builder->where('id_eresep', 'like', '%'.$keyword.'%')
                    ->orWhereHas('pasien', function ($pasienQuery) use ($keyword) {
                        $pasienQuery->where('nama_pasien', 'like', '%'.$keyword.'%')
                            ->orWhere('no_rm', 'like', '%'.$keyword.'%');
                    })
                    ->orWhereHas('rme', function ($rmeQuery) use ($keyword) {
                        $rmeQuery->where('id_rme', 'like', '%'.$keyword.'%');
                    });
            });
        }

        $ereceps = $query->paginate(15)->withQueryString();

        return view('dokter.ui.eresep_index', [
            'ereceps' => $ereceps,
            'keyword' => $keyword,
        ]);
    }

    public function bulkDelete(Request $request): RedirectResponse
    {
        $payload = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['string'],
        ]);

        $ids = array_values(array_filter($payload['ids']));
        if ($ids === []) {
            return back()->with('error', 'Pilih minimal 1 e-Resep.');
        }

        $deleted = 0;

        DB::transaction(function () use ($ids, &$deleted) {
            $ereceps = EResep::query()
                ->whereIn('id_eresep', $ids)
                ->get();

            foreach ($ereceps as $eresep) {
                $eresep->items()->delete();
                $eresep->delete();
                $deleted++;
            }
        });

        return back()->with('success', "{$deleted} e-Resep berhasil dihapus.");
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
