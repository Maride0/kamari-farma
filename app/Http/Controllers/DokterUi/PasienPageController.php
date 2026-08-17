<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PasienPageController extends Controller
{
    public function index(Request $request): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $query = Pasien::query();
        $keyword = trim((string) $request->get('q'));

        if ($keyword !== '') {
            $query->where(function ($builder) use ($keyword) {
                $builder->where('nama_pasien', 'like', "%{$keyword}%")
                    ->orWhere('no_rm', 'like', "%{$keyword}%")
                    ->orWhere('id_pasien', 'like', "%{$keyword}%")
                    ->orWhere('no_telp', 'like', "%{$keyword}%");
            });
        }

        $pasiens = $query->orderBy('nama_pasien')->paginate(15)->withQueryString();

        return view('dokter.ui.pasien_index', [
            'pasiens' => $pasiens,
            'keyword' => $keyword,
        ]);
    }

    public function show(Pasien $pasien): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        $pasien->load(['rmes' => function ($query) use ($dokter) {
            $query->where(function ($builder) use ($dokter) {
                $builder->where('status_rme', Rme::STATUS_FINAL)
                    ->orWhere('id_dokter', $dokter->id_dokter);
            });
            $query->orderByDesc('tgl_kunjungan')->orderByDesc('created_at');
        }]);

        return view('dokter.ui.pasien_show', [
            'pasien' => $pasien,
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
