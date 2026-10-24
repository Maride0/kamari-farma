<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Satuan;
use App\Services\MasterDataDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SatuanController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->input('q'));

        $query = Satuan::query();

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('kode', 'like', "%{$search}%")
                    ->orWhere('nama', 'like', "%{$search}%");
            });
        }

        $satuans = $query
            ->orderBy('kode')
            ->paginate(10)
            ->withQueryString();

        return view('admin.satuan.index', compact('satuans', 'search'));
    }

    public function create(): View
    {
        return view('admin.satuan.form', ['satuan' => new Satuan]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePayload($request);
        $validated['kode'] = strtolower($validated['kode']);

        Satuan::create($validated);

        return redirect()
            ->route('admin.satuan.index')
            ->with('success', 'Satuan berhasil dibuat.');
    }

    public function edit(Satuan $satuan): View
    {
        return view('admin.satuan.form', compact('satuan'));
    }

    public function update(Request $request, Satuan $satuan, MasterDataDeletionService $deletions): RedirectResponse
    {
        $validated = $this->validatePayload($request, $satuan->id);
        $validated['kode'] = strtolower($validated['kode']);
        $deletions->assertSatuanCodeEditable($satuan, $validated['kode']);

        $satuan->update($validated);

        return redirect()
            ->route('admin.satuan.index')
            ->with('success', 'Satuan berhasil diperbarui.');
    }

    public function destroy(Satuan $satuan, MasterDataDeletionService $deletions): RedirectResponse
    {
        if (! $deletions->deleteSatuan($satuan)) {
            return redirect()
                ->back()
                ->with('error', 'Satuan sudah digunakan pada item dan tidak dapat dihapus.');
        }

        return redirect()
            ->back()
            ->with('success', 'Satuan berhasil dihapus.');
    }

    private function validatePayload(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'kode' => [
                'required',
                'string',
                'max:30',
                'regex:/^[a-z0-9_-]+$/',
                'unique:satuans,kode'.($ignoreId ? ','.$ignoreId : ''),
            ],
            'nama' => ['required', 'string', 'max:80'],
        ]);
    }
}
