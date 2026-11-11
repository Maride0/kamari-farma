<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kasir\ItemStoreRequest;
use App\Http\Requests\Kasir\ItemUpdateRequest;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Satuan;
use App\Services\Kasir\ItemService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ItemController extends Controller
{
    public function __construct(private readonly ItemService $itemService) {}

    public function index(Request $request): View
    {
        $search = $request->input('q');
        $tipeItem = $request->input('tipe_item');
        $isActive = $request->input('is_active');
        $validated = $request->validate(['satuan_id' => ['nullable', 'integer', Rule::exists('satuans', 'id')]]);
        $satuanId = $validated['satuan_id'] ?? null;
        $satuans = Satuan::orderBy('nama')->get(['id', 'nama', 'kode']);

        $query = Item::query()->with(['akunPendapatan', 'itemUnits.satuan']);

        if ($search) {
            $query->where(function ($subQuery) use ($search) {
                $subQuery
                    ->where('nama_item', 'like', "%{$search}%")
                    ->orWhere('id_item', 'like', "%{$search}%");
            });
        }

        if (in_array($tipeItem, ['obat', 'jasa', 'lainnya'], true)) {
            $query->where('tipe_item', $tipeItem);
        }

        if ($isActive === '1' || $isActive === '0') {
            $query->where('is_active', $isActive === '1');
        }

        if ($satuanId !== null) {
            $query->whereHas('itemUnits', fn ($units) => $units
                ->where('is_default', true)->where('satuan_id', $satuanId));
        }

        $sorting = ['price_asc' => ['harga_default', 'asc'], 'price_desc' => ['harga_default', 'desc'],
            'stock_asc' => ['stok', 'asc'], 'stock_desc' => ['stok', 'desc']];
        $requestedSort = $request->string('sort')->toString();
        $sort = isset($sorting[$requestedSort]) ? $requestedSort : null;
        if ($sort !== null) {
            $query->orderBy(...$sorting[$sort]);
        }
        $items = $query
            ->orderBy('nama_item')->orderBy('id_item')
            ->paginate(10)
            ->withQueryString();

        return view('admin.items.index', compact('items', 'search', 'tipeItem', 'isActive', 'sort', 'satuanId', 'satuans'));
    }

    public function create(): View
    {
        $satuans = Satuan::orderBy('nama')->get();
        $baseUnits = $this->baseUnits();
        $packagingUnits = $this->packagingUnits();

        return view('admin.items.create', compact('satuans', 'baseUnits', 'packagingUnits'));
    }

    public function store(ItemStoreRequest $request): RedirectResponse
    {
        return DB::transaction(function () use ($request) {
            $validated = $request->validated();
            unset($validated['satuan']);
            $unitPayload = $this->validateUnitPayload($request, $validated['tipe_item'] ?? null);
            $item = $this->itemService->create(
                $validated,
                $request->has('is_active'),
                $request->boolean('is_active'),
            );
            $this->syncUnitsFromPayload($item, $unitPayload, $validated['tipe_item'] ?? null);
            app(\App\Services\MedicineStrengthService::class)->saveAdminInput(
                $item,
                $request->only(['strength_value', 'strength_unit', 'dose_calculation_enabled']),
            );

            return redirect()
                ->route('admin.items.index')
                ->with('success', 'Item berhasil dibuat.');

        });
    }

    public function edit(Item $item): View
    {
        $item->loadMissing('itemUnits.satuan');
        $satuans = Satuan::orderBy('nama')->get();
        $baseUnits = $this->baseUnits();
        $packagingUnits = $this->packagingUnits();

        return view('admin.items.edit', compact('item', 'satuans', 'baseUnits', 'packagingUnits'));
    }

    public function update(ItemUpdateRequest $request, Item $item): RedirectResponse
    {
        return DB::transaction(function () use ($request, $item) {
            $validated = $request->validated();
            $strengthService = app(\App\Services\MedicineStrengthService::class);
            if ($item->id_item === \App\Services\Kasir\RacikanPosComponentService::FEE_ITEM_ID) {
                $strengthService->saveAdminInput($item, [], 'jasa', 'jasa');
                $request->validate([
                    'tipe_item' => ['required', Rule::in(['jasa'])],
                    'harga_default' => ['required', 'integer', 'min:1'],
                    'id_item' => ['sometimes', Rule::in([\App\Services\Kasir\RacikanPosComponentService::FEE_ITEM_ID])],
                    'kode_akun_pendapatan' => ['sometimes', Rule::in(['415'])],
                ]);
                $account = \App\Models\Coa::find('415');
                if (! $account || $account->status !== 'aktif' || ! in_array($account->tipe, ['pendapatan', 'revenue'], true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['harga_default' => 'Akun pendapatan Jasa Racik (415) harus aktif dan valid.']);
                }
                unset($validated['stok'], $validated['satuan']);
                $validated['kode_akun_pendapatan'] = '415';
                $this->itemService->update($item, $validated, $request->boolean('is_active'));
                $this->itemService->syncServiceUnit($item->refresh());

                return redirect()->route('admin.items.index')->with('success', 'Harga Jasa Racik berhasil diperbarui.');
            }
            if ($item->tipe_item === 'jasa' && $validated['tipe_item'] === 'jasa' && $item->itemUnits()->exists()) {
                // A price edit must not rebuild an existing service's unit configuration.
                unset($validated['stok'], $validated['satuan']);
                $this->itemService->update($item, $validated, $request->boolean('is_active'));
                $this->itemService->syncServiceUnit($item->refresh());

                return redirect()->route('admin.items.index')->with('success', 'Item berhasil diperbarui.');
            }
            unset($validated['satuan']);
            $unitPayload = $this->validateUnitPayload($request, $validated['tipe_item'] ?? null);
            $targetBaseCode = ($validated['tipe_item'] ?? null) === 'jasa'
                ? $this->itemService->serviceUnitCode($item)
                : $this->itemService->resolveBaseUnitCode(
                    (string) ($unitPayload['satuan_utama'] ?? 'unit'),
                    $unitPayload['satuan_lainnya'] ?? [],
                );
            $strengthInput = $request->only(['strength_value', 'strength_unit', 'dose_calculation_enabled']);
            $targetSupportsStrength = ($validated['tipe_item'] ?? null) === 'obat'
                && $strengthService->supportsBaseCode($targetBaseCode);
            $deferStrengthInput = $targetSupportsStrength && $strengthInput !== []
                && $strengthService->baseCode($item) !== strtoupper($targetBaseCode);
            if (! $targetSupportsStrength || ($strengthInput !== [] && ! $deferStrengthInput)) {
                $strengthService->saveAdminInput($item, $strengthInput, $targetBaseCode, $validated['tipe_item'] ?? null);
            }
            $this->itemService->update($item, $validated, $request->boolean('is_active'));
            $this->syncUnitsFromPayload($item->refresh(), $unitPayload, $validated['tipe_item'] ?? null, $request->exists('satuan_lainnya'));
            if ($deferStrengthInput) {
                $strengthService->saveAdminInput($item->refresh(), $strengthInput, $targetBaseCode, $validated['tipe_item'] ?? null);
            }

            return redirect()
                ->route('admin.items.index')
                ->with('success', 'Item berhasil diperbarui.');

        });
    }

    public function updateUnits(Request $request, Item $item): RedirectResponse
    {
        return DB::transaction(function () use ($request, $item) {
            if ($item->tipe_item === 'jasa') {
                return redirect()
                    ->back()
                    ->with('error', 'Item jasa tidak bisa diubah satuannya.');
            }

            $validated = $request->validate([
                'units' => ['required', 'array', 'min:1'],
                'units.*.satuan_id' => ['required', 'integer', Rule::exists('satuans', 'id')],
                'units.*.factor_to_base' => ['required', 'integer', 'min:1'],
                'default_unit' => ['required', 'integer'],
            ]);

            $unitRows = collect($validated['units']);
            $defaultId = (int) $validated['default_unit'];

            if (! $unitRows->contains(fn ($row) => (int) $row['satuan_id'] === $defaultId)) {
                return redirect()
                    ->back()
                    ->with('error', 'Satuan default harus dipilih dari daftar unit.')
                    ->withInput();
            }

            if ($unitRows->where('factor_to_base', 1)->count() !== 1) {
                return redirect()
                    ->back()
                    ->with('error', 'Harus ada tepat satu satuan dasar dengan faktor 1.')
                    ->withInput();
            }

            $handledIds = [];
            foreach ($unitRows as $row) {
                $satuanId = (int) $row['satuan_id'];
                $factor = (int) $row['factor_to_base'];

                $unit = ItemUnit::updateOrCreate(
                    [
                        'id_item' => $item->id_item,
                        'satuan_id' => $satuanId,
                    ],
                    [
                        'factor_to_base' => $factor,
                        'is_default' => $satuanId === $defaultId,
                    ]
                );

                $handledIds[] = $unit->id;
            }

            ItemUnit::where('id_item', $item->id_item)
                ->whereNotIn('id', $handledIds)
                ->delete();

            $strength = app(\App\Services\MedicineStrengthService::class);
            $strength->clearIfUnsupportedBase($item->fresh());
            $strength->validate($item->fresh());
            $this->itemService->syncLegacySatuan($item->refresh());

            return redirect()
                ->back()
                ->with('success', 'Unit penjualan berhasil diperbarui.');

        });
    }

    public function destroyUnit(Item $item, ItemUnit $unit): RedirectResponse
    {
        return DB::transaction(function () use ($item, $unit) {
            if ($unit->id_item !== $item->id_item) {
                return redirect()
                    ->back()
                    ->with('error', 'Unit tidak ditemukan pada item ini.');
            }

            $remaining = ItemUnit::where('id_item', $item->id_item)
                ->where('id', '!=', $unit->id)
                ->count();

            if ($remaining < 1) {
                return redirect()
                    ->back()
                    ->with('error', 'Item harus memiliki minimal 1 unit.');
            }

            $unit->delete();

            return redirect()
                ->back()
                ->with('success', 'Unit berhasil dihapus.');

        });
    }

    public function destroy(Item $item): RedirectResponse
    {
        $deleted = $this->itemService->deleteOrArchive($item);

        return redirect()
            ->back()
            ->with('success', $deleted
                ? 'Item berhasil dihapus.'
                : 'Item sudah digunakan atau diperlukan sistem, sehingga dinonaktifkan.');
    }

    public function toggle(Item $item): RedirectResponse
    {
        $item->is_active = ! $item->is_active;
        $item->save();

        return redirect()
            ->back()
            ->with('success', 'Status item diperbarui.');
    }

    public function bulkDelete(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['string', 'distinct', Rule::exists('items', 'id_item')],
        ]);

        [$deleted, $deactivated] = $this->itemService->bulkDeleteOrArchive(
            Item::whereIn('id_item', $validated['items'])->get()
        );

        return redirect()
            ->back()
            ->with('success', "{$deleted} item berhasil dihapus. {$deactivated} item tidak dapat dihapus dan telah dinonaktifkan.");
    }

    public function bulkToggle(Request $request): RedirectResponse
    {
        $ids = $request->input('ids', []);
        $action = $request->input('action');
        if (empty($ids) || ! in_array($action, ['activate', 'deactivate'], true)) {
            return redirect()
                ->back()
                ->with('error', 'Aksi bulk tidak valid.');
        }

        $newStatus = $action === 'activate';
        $this->itemService->bulkToggle(Item::whereIn('id_item', $ids)->get(), $newStatus);

        return redirect()
            ->back()
            ->with('success', 'Status item terpilih berhasil diperbarui.');
    }

    private function syncUnitsFromRequest(Request $request, Item $item): void
    {
        $payload = $this->validateUnitPayload($request, $item->tipe_item);
        $this->syncUnitsFromPayload($item, $payload, $item->tipe_item);
    }

    private function syncUnitsFromPayload(Item $item, array $payload, ?string $tipeItem, bool $replaceUnitConfiguration = true): void
    {
        $isJasa = $tipeItem === 'jasa';
        $utama = $isJasa ? $this->itemService->serviceUnitCode($item) : ($payload['satuan_utama'] ?? 'unit');
        $rows = $payload['satuan_lainnya'] ?? [];

        if (! $replaceUnitConfiguration && ! $isJasa) {
            $this->itemService->selectExistingSellingUnit($item, $utama);

            return;
        }

        $this->itemService->syncItemUnitsFromEquivalence($item, $utama, $rows);
    }

    private function validateUnitPayload(Request $request, ?string $tipeItem): array
    {
        $allUnits = Satuan::pluck('kode')->all();
        $smallUnits = ['tablet', 'kaplet', 'kapsul', 'ml', 'unit'];
        $packagingUnits = ['strip', 'blister', 'box'];
        $containerUnits = ['botol', 'tube'];
        $isJasa = $tipeItem === 'jasa';

        $rules = [
            'satuan_utama' => ['required', Rule::in($allUnits)],
            'satuan_lainnya' => ['nullable', 'array'],
            'satuan_lainnya.*.jumlah' => ['required_with:satuan_lainnya.*.satuan', 'integer', 'min:1'],
            'satuan_lainnya.*.satuan' => ['required_with:satuan_lainnya.*.jumlah', Rule::in($allUnits)],
        ];

        $messages = [
            'satuan_utama.required' => 'Satuan utama wajib dipilih.',
            'satuan_lainnya.*.jumlah.required_with' => 'Isi per satuan wajib diisi.',
            'satuan_lainnya.*.jumlah.min' => 'Isi per satuan minimal 1.',
            'satuan_lainnya.*.satuan.required_with' => 'Satuan kecil wajib dipilih.',
        ];

        $validated = $request->validate($rules, $messages);

        if ($isJasa) {
            return ['satuan_utama' => 'unit', 'satuan_lainnya' => []];
        }

        $utama = $validated['satuan_utama'] ?? null;
        $rows = collect($validated['satuan_lainnya'] ?? []);

        if (! $utama) {
            return $validated;
        }

        if (in_array($utama, $smallUnits, true)) {
            if ($rows->isNotEmpty()) {
                return redirect()
                    ->back()
                    ->with('error', 'Satuan utama sudah satuan terkecil, tidak perlu satuan lainnya.')
                    ->withInput()
                    ->throwResponse();
            }

            return $validated;
        }

        if (in_array($utama, $packagingUnits, true)) {
            $invalid = $rows->first(fn ($row) => ! in_array($row['satuan'], $smallUnits, true));
            if ($invalid) {
                return redirect()
                    ->back()
                    ->with('error', 'Satuan kecil untuk '.strtoupper($utama).' harus TABLET/KAPLET/KAPSUL/ML/UNIT.')
                    ->withInput()
                    ->throwResponse();
            }

            return $validated;
        }

        if (in_array($utama, $containerUnits, true)) {
            $invalid = $rows->first(fn ($row) => ! in_array($row['satuan'], ['ml', 'unit'], true));
            if ($invalid) {
                return redirect()
                    ->back()
                    ->with('error', 'Satuan kecil untuk '.strtoupper($utama).' harus ML/UNIT.')
                    ->withInput()
                    ->throwResponse();
            }
        }

        $duplicate = $rows->groupBy('satuan')->first(fn ($group) => $group->count() > 1);
        if ($duplicate) {
            return redirect()
                ->back()
                ->with('error', 'Satuan kecil tidak boleh duplikat.')
                ->withInput()
                ->throwResponse();
        }

        if ($rows->contains(fn ($row) => $row['satuan'] === $utama)) {
            return redirect()
                ->back()
                ->with('error', 'Satuan kecil tidak boleh sama dengan satuan utama.')
                ->withInput()
                ->throwResponse();
        }

        return $validated;
    }

    private function baseUnits(): array
    {
        return ['tablet', 'kaplet', 'kapsul', 'botol', 'tube', 'ml', 'unit'];
    }

    private function packagingUnits(): array
    {
        return ['strip', 'blister', 'box'];
    }
}
