<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kasir\CoaStoreRequest;
use App\Http\Requests\Kasir\CoaUpdateRequest;
use App\Models\Coa;
use App\Models\CoaHeader;
use Illuminate\Database\QueryException;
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

        return view('admin.coa.index', [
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
        $headers = Schema::hasTable('coa_headers')
            ? CoaHeader::orderBy('code')->get()
            : collect();

        return view('admin.coa.create', [
            'tipeOptions' => CoaHeader::TYPE_OPTIONS,
            'hasIsActive' => $hasIsActive,
            'headers' => $headers,
        ]);
    }

    public function store(CoaStoreRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $hasIsActive = Schema::hasColumn('coas', 'is_active');
        $this->syncHeaderName($validated);

        $coa = new Coa;
        $coa->fill($validated);

        if ($hasIsActive) {
            $coa->is_active = $request->boolean('is_active');
        }

        $coa->save();

        return redirect()
            ->route('admin.coa.index')
            ->with('success', 'COA berhasil dibuat.');
    }

    public function edit(Coa $coa): View
    {
        $hasIsActive = Schema::hasColumn('coas', 'is_active');
        $headers = Schema::hasTable('coa_headers')
            ? CoaHeader::orderBy('code')->get()
            : collect();

        return view('admin.coa.edit', [
            'coa' => $coa,
            'tipeOptions' => CoaHeader::TYPE_OPTIONS,
            'hasIsActive' => $hasIsActive,
            'headers' => $headers,
        ]);
    }

    public function update(CoaUpdateRequest $request, Coa $coa): RedirectResponse
    {
        $validated = $request->validated();
        $hasIsActive = Schema::hasColumn('coas', 'is_active');
        $this->syncHeaderName($validated);

        $coa->fill($validated);

        if ($hasIsActive) {
            $coa->is_active = $request->boolean('is_active');
        }

        $coa->save();

        return redirect()
            ->route('admin.coa.index')
            ->with('success', 'COA berhasil diperbarui.');
    }

    public function destroy(Coa $coa): RedirectResponse
    {
        if (\App\Models\JurnalEntry::where('kode_akun', $coa->kode_akun)->exists()) {
            return redirect()
                ->back()
                ->with('error', 'COA sudah digunakan pada jurnal dan tidak bisa dihapus.');
        }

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

    private function syncHeaderName(array &$payload): void
    {
        if (! Schema::hasTable('coa_headers')) {
            return;
        }

        $headerId = $payload['header_id'] ?? null;
        if (! $headerId) {
            return;
        }

        $header = CoaHeader::find($headerId);
        if ($header) {
            $payload['header_akun'] = $header->name;
        }
    }
}
