<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kasir\CoaStoreRequest;
use App\Http\Requests\Kasir\CoaUpdateRequest;
use App\Models\Coa;
use App\Models\CoaOpeningBalance;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class CoaController extends Controller
{
    private const TIPE_OPTIONS = [
        'asset' => 'Asset',
        'liability' => 'Liability',
        'equity' => 'Equity',
        'revenue' => 'Revenue',
        'expense' => 'Expense',
    ];
    private const OPENING_ALLOWED_TYPES = ['asset', 'liability', 'equity'];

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
            'openingBalance' => null,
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
        $this->upsertOpeningBalance($request, $coa);

        return redirect()
            ->route('kasir.coa.index')
            ->with('success', 'COA berhasil dibuat.');
    }

    public function edit(Coa $coa): View
    {
        $hasIsActive = Schema::hasColumn('coas', 'is_active');
        $openingBalance = null;
        if (Schema::hasTable('coa_opening_balances')) {
            $openingBalance = CoaOpeningBalance::where('kode_akun', $coa->kode_akun)
                ->orderByDesc('as_of_date')
                ->with(['createdBy', 'updatedBy'])
                ->first();
        }

        return view('kasir.coa.edit', [
            'coa' => $coa,
            'tipeOptions' => self::TIPE_OPTIONS,
            'hasIsActive' => $hasIsActive,
            'openingBalance' => $openingBalance,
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
        $this->upsertOpeningBalance($request, $coa);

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

    private function upsertOpeningBalance(Request $request, Coa $coa): void
    {
        if (! in_array($coa->tipe, self::OPENING_ALLOWED_TYPES, true)) {
            return;
        }

        if (! Schema::hasTable('coa_opening_balances')) {
            return;
        }

        $asOf = $request->input('opening_as_of_date');
        $amount = $request->input('opening_amount');

        if ($asOf === null || $asOf === '' || $amount === null || $amount === '') {
            return;
        }

        $notes = $request->input('opening_notes');
        $userId = auth()->id();

        $opening = CoaOpeningBalance::where('kode_akun', $coa->kode_akun)
            ->where('as_of_date', $asOf)
            ->first();

        if ($opening) {
            $opening->amount = (int) $amount;
            $opening->notes = $notes;
            if ($userId) {
                $opening->updated_by = $userId;
            }
            $opening->save();
            return;
        }

        $opening = new CoaOpeningBalance([
            'kode_akun' => $coa->kode_akun,
            'as_of_date' => $asOf,
            'amount' => (int) $amount,
            'notes' => $notes,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);
        $opening->save();
    }
}
