<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\ItemUnit;
use App\Models\Satuan;
use Illuminate\Database\QueryException;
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

        return view('kasir.satuan.index', compact('satuans', 'search'));
    }

    public function create(): View
    {
        return view('kasir.satuan.form', ['satuan' => new Satuan()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePayload($request);
        $validated['kode'] = strtolower($validated['kode']);

        Satuan::create($validated);

        return redirect()
            ->route('kasir.satuan.index')
            ->with('success', 'Satuan berhasil dibuat.');
    }

    public function edit(Satuan $satuan): View
    {
        return view('kasir.satuan.form', compact('satuan'));
    }

    public function update(Request $request, Satuan $satuan): RedirectResponse
    {
        $validated = $this->validatePayload($request, $satuan->id);
        $validated['kode'] = strtolower($validated['kode']);

        $satuan->update($validated);

        return redirect()
            ->route('kasir.satuan.index')
            ->with('success', 'Satuan berhasil diperbarui.');
    }

    public function destroy(Satuan $satuan): RedirectResponse
    {
        if (ItemUnit::where('satuan_id', $satuan->id)->exists()) {
            return redirect()
                ->back()
                ->with('error', 'Satuan masih digunakan pada item. Hapus unit di item terlebih dahulu.');
        }

        try {
            $satuan->delete();
        } catch (QueryException $exception) {
            return redirect()
                ->back()
                ->with('error', 'Satuan tidak bisa dihapus.');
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
