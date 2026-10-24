<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Pasien;
use App\Services\Kasir\PasienService;
use App\Services\MasterDataDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PasienController extends Controller
{
    public function __construct(
        private readonly PasienService $pasienService,
        private readonly MasterDataDeletionService $deletionService,
    ) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));

        $query = Pasien::query();

        if ($search !== '') {
            $query->where(function ($subQuery) use ($search) {
                $subQuery
                    ->where('nama_pasien', 'like', "%{$search}%")
                    ->orWhere('no_rm', 'like', "%{$search}%")
                    ->orWhere('no_telp', 'like', "%{$search}%");
            });
        }

        $pasiens = $query
            ->orderBy('nama_pasien')
            ->paginate(10)
            ->withQueryString();

        return view('kasir.pasien.index', compact('pasiens', 'search'));
    }

    public function create(): View
    {
        return view('kasir.pasien.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'nama_pasien' => ['required', 'string', 'max:255'],
            'nik' => ['nullable', 'digits:16'],
            'tgl_lahir' => ['required', 'date'],
            'jenis_kelamin' => ['required', 'in:L,P'],
            'alamat' => ['nullable', 'string', 'max:255'],
            'no_telp' => ['required', 'string', 'max:20', 'unique:pasiens,no_telp'],
        ], [
            'no_telp.required' => 'No telepon wajib diisi.',
            'no_telp.unique' => 'No telepon sudah terdaftar.',
        ]);

        $this->pasienService->create($validated);

        return redirect()
            ->route('kasir.pasien.index')
            ->with('success', 'Pasien berhasil ditambahkan.');
    }

    public function edit(Pasien $pasien): View
    {
        return view('kasir.pasien.edit', compact('pasien'));
    }

    public function update(Request $request, Pasien $pasien): RedirectResponse
    {
        $validated = $request->validate([
            'nama_pasien' => ['required', 'string', 'max:255'],
            'nik' => ['nullable', 'digits:16'],
            'tgl_lahir' => ['required', 'date'],
            'jenis_kelamin' => ['required', 'in:L,P'],
            'alamat' => ['nullable', 'string', 'max:255'],
            'no_telp' => ['required', 'string', 'max:20', 'unique:pasiens,no_telp,'.$pasien->id_pasien.',id_pasien'],
        ], [
            'no_telp.required' => 'No telepon wajib diisi.',
            'no_telp.unique' => 'No telepon sudah terdaftar.',
        ]);

        $this->pasienService->update($pasien, $validated);

        return redirect()
            ->route('kasir.pasien.index')
            ->with('success', 'Data pasien diperbarui.');
    }

    public function bulkDelete(Request $request): RedirectResponse
    {
        $payload = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['string', 'exists:pasiens,id_pasien'],
        ]);

        $pasiens = Pasien::whereIn('id_pasien', array_unique($payload['ids']))->get();

        $deleted = 0;
        $protected = 0;

        foreach ($pasiens as $pasien) {
            if ($this->deletionService->deletePatient($pasien)) {
                $deleted++;
            } else {
                $protected++;
            }
        }

        $message = "{$deleted} data berhasil dihapus.";
        if ($protected > 0) {
            $message .= " {$protected} data tidak dapat dihapus karena sudah memiliki riwayat.";
        }

        return redirect()
            ->route('kasir.pasien.index')
            ->with('success', $message);
    }
}
