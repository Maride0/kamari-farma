<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Rme;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RmeIndexPageController extends Controller
{
    public function index(Request $request): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $keyword = trim((string) $request->get('q'));
        $tanggal = $request->get('tanggal');

        $query = Rme::with(['pasien', 'dokter.user', 'visitRegistration'])
            ->where(function ($builder) use ($dokter) {
                $builder->where('status_rme', Rme::STATUS_FINAL)
                    ->orWhere('id_dokter', $dokter->id_dokter);
            })
            ->orderByDesc('tgl_kunjungan')
            ->orderByDesc('created_at');

        if ($keyword !== '') {
            $query->where(function ($builder) use ($keyword) {
                $builder->whereHas('pasien', function ($pasienQuery) use ($keyword) {
                    $pasienQuery->where('nama_pasien', 'like', "%{$keyword}%")
                        ->orWhere('no_rm', 'like', "%{$keyword}%")
                        ->orWhere('no_telp', 'like', "%{$keyword}%");
                })->orWhere('id_rme', 'like', "%{$keyword}%");
            });
        }

        if ($tanggal) {
            $query->whereDate('tgl_kunjungan', $tanggal);
        }

        $rmes = $query->paginate(15)->withQueryString();

        return view('dokter.ui.rme_index', [
            'rmes' => $rmes,
            'keyword' => $keyword,
            'tanggal' => $tanggal,
            'dokter' => $dokter,
        ]);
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
