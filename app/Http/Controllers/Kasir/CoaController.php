<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kasir\CoaStoreRequest;
use App\Http\Requests\Kasir\CoaUpdateRequest;
use App\Models\Coa;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class CoaController extends Controller
{
    private const TIPE_OPTIONS = [
        'aset' => 'Aset',
        'kewajiban' => 'Kewajiban',
        'ekuitas' => 'Ekuitas',
        'pendapatan' => 'Pendapatan',
        'beban' => 'Beban',
    ];

    public function index(Request $request): View
    {
        $search = $request->input('q');

        $query = Coa::query();

        if ($search) {
            $query->where(function ($subQuery) use ($search) {
                $subQuery
                    ->where('kode_akun', 'like', "%{$search}%")
                    ->orWhere('nama_akun', 'like', "%{$search}%");
            });
        }

        $coas = $query
            ->orderBy('kode_akun')
            ->paginate(10)
            ->withQueryString();

        $hasIsActive = Schema::hasColumn('coas', 'is_active');

        return view('kasir.coa.index', [
            'coas' => $coas,
            'search' => $search,
            'hasIsActive' => $hasIsActive,
        ]);
    }

    public function create(): View
    {
        $hasIsActive = Schema::hasColumn('coas', 'is_active');

        return view('kasir.coa.create', [
            'tipeOptions' => self::TIPE_OPTIONS,
            'hasIsActive' => $hasIsActive,
        ]);
    }

    public function store(CoaStoreRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $hasIsActive = Schema::hasColumn('coas', 'is_active');

        $coa = new Coa();
        $coa->fill($validated);

        if ($hasIsActive) {
            $coa->is_active = $request->boolean('is_active');
        }

        $coa->save();

        return redirect()
            ->route('kasir.coa.index')
            ->with('success', 'COA berhasil dibuat.');
    }

    public function edit(Coa $coa): View
    {
        $hasIsActive = Schema::hasColumn('coas', 'is_active');
        return view('kasir.coa.edit', [
            'coa' => $coa,
            'tipeOptions' => self::TIPE_OPTIONS,
            'hasIsActive' => $hasIsActive,
        ]);
    }

    public function update(CoaUpdateRequest $request, Coa $coa): RedirectResponse
    {
        $validated = $request->validated();
        $hasIsActive = Schema::hasColumn('coas', 'is_active');

        $coa->fill($validated);

        if ($hasIsActive) {
            $coa->is_active = $request->boolean('is_active');
        }

        $coa->save();

        return redirect()
            ->route('kasir.coa.index')
            ->with('success', 'COA berhasil diperbarui.');
    }

    public function destroy(Coa $coa): RedirectResponse
    {
        try {
            $coa->delete();
        } catch (QueryException $exception) {
            return redirect()
                ->back()
                ->with('error', 'COA is in use and cannot be deleted.');
        }

        return redirect()
            ->back()
            ->with('success', 'COA berhasil dihapus.');
    }

}
