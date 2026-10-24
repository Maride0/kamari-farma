<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kasir\CoaStoreRequest;
use App\Http\Requests\Kasir\CoaUpdateRequest;
use App\Models\Coa;
use App\Models\CoaHeader;
use App\Services\MasterDataDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class CoaController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'kode_akun' => ['nullable', 'string', 'max:20'],
            'tipe' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(CoaHeader::TYPE_OPTIONS))],
            'header_id' => ['nullable', \Illuminate\Validation\Rule::in(
                CoaHeader::pluck('id')->map(fn ($id) => (string) $id)->push('unassigned')->all()
            )],
            'status' => ['nullable', \Illuminate\Validation\Rule::in(['aktif', 'nonaktif'])],
            'sort' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Coa::MASTER_SORTS))],
        ]);
        $search = $filters['q'] ?? '';
        $headers = CoaHeader::orderBy('code')->get();
        $coas = Coa::with('header')->forMasterList($filters)
            ->paginate(10)
            ->withQueryString();

        $hasIsActive = Schema::hasColumn('coas', 'is_active');

        return view('kasir.coa.index', [
            'coas' => $coas,
            'search' => $search,
            'hasIsActive' => $hasIsActive,
            'filters' => $filters,
            'headers' => $headers,
            'tipeOptions' => CoaHeader::TYPE_OPTIONS,
        ]);
    }

    public function create(): View
    {
        $hasIsActive = Schema::hasColumn('coas', 'is_active');

        return view('kasir.coa.create', [
            'tipeOptions' => CoaHeader::TYPE_OPTIONS,
            'hasIsActive' => $hasIsActive,
            'headers' => CoaHeader::orderBy('code')->get(),
        ]);
    }

    public function store(CoaStoreRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $hasIsActive = Schema::hasColumn('coas', 'is_active');
        $validated['header_akun'] = CoaHeader::findOrFail($validated['header_id'])->name;

        $coa = new Coa;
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
            'tipeOptions' => CoaHeader::TYPE_OPTIONS,
            'hasIsActive' => $hasIsActive,
            'headers' => CoaHeader::orderBy('code')->get(),
        ]);
    }

    public function update(CoaUpdateRequest $request, Coa $coa): RedirectResponse
    {
        $validated = $request->validated();
        $hasIsActive = Schema::hasColumn('coas', 'is_active');
        $validated['header_akun'] = CoaHeader::findOrFail($validated['header_id'])->name;

        $coa->fill($validated);

        if ($hasIsActive) {
            $coa->is_active = $request->boolean('is_active');
        }

        $coa->save();

        return redirect()
            ->route('kasir.coa.index')
            ->with('success', 'COA berhasil diperbarui.');
    }

    public function destroy(Coa $coa, MasterDataDeletionService $deletions): RedirectResponse
    {
        if (! $deletions->deleteCoa($coa)) {
            return redirect()
                ->back()
                ->with('error', 'COA digunakan oleh pemetaan atau riwayat akuntansi dan tidak dapat dihapus. Nonaktifkan jika tidak lagi digunakan.');
        }

        return redirect()
            ->back()
            ->with('success', 'COA berhasil dihapus.');
    }
}
