<?php

namespace App\Http\Controllers\Kasir;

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
            ->orderBy('nama_item')
            ->orderBy('id_item')
            ->paginate(10)
            ->withQueryString();

        return view('kasir.items.index', compact('items', 'search', 'tipeItem', 'isActive', 'sort', 'satuanId', 'satuans'));
    }

    public function create(): View
    {
        $satuans = Satuan::orderBy('nama')->get();
        $baseUnits = $this->baseUnits();
        $packagingUnits = $this->packagingUnits();

        return view('kasir.items.create', compact('satuans', 'baseUnits', 'packagingUnits'));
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

            return redirect()
                ->route('kasir.items.index')
                ->with('success', 'Item berhasil dibuat.');

        });
    }

    public function edit(Item $item): View
    {
        $item->loadMissing('itemUnits.satuan');
        $satuans = Satuan::orderBy('nama')->get();
        $baseUnits = $this->baseUnits();
        $packagingUnits = $this->packagingUnits();

        return view('kasir.items.edit', compact('item', 'satuans', 'baseUnits', 'packagingUnits'));
    }

    public function update(ItemUpdateRequest $request, Item $item): RedirectResponse
    {
        return DB::transaction(function () use ($request, $item) {
            $validated = $request->validated();
            unset($validated['satuan']);
            $unitPayload = $this->validateUnitPayload($request, $validated['tipe_item'] ?? null);
            $targetBaseCode = ($validated['tipe_item'] ?? null) === 'jasa'
                ? $this->itemService->serviceUnitCode($item)
                : $this->itemService->resolveBaseUnitCode(
                    (string) ($unitPayload['satuan_utama'] ?? 'unit'),
                    $unitPayload['satuan_lainnya'] ?? [],
                );
            app(\App\Services\MedicineStrengthService::class)->saveAdminInput(
                $item,
                [],
                $targetBaseCode,
                $validated['tipe_item'] ?? null,
            );
            $this->itemService->update($item, $validated, $request->boolean('is_active'));
            $this->syncUnitsFromPayload($item->refresh(), $unitPayload, $validated['tipe_item'] ?? null, $request->exists('satuan_lainnya'));

            return redirect()
                ->route('kasir.items.index')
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

        if ($isJasa) {
            $rules['satuan_utama'] = ['nullable'];
        }

        $payload = $request->validate($rules);
        if (! $isJasa && empty($payload['satuan_utama'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'satuan_utama' => 'Satuan utama wajib dipilih.',
            ]);
        }

        $utama = strtolower((string) ($payload['satuan_utama'] ?? ''));
        $rows = collect($payload['satuan_lainnya'] ?? [])
            ->filter(fn ($row) => ! empty($row['satuan']) && ! empty($row['jumlah']))
            ->map(function ($row) {
                return [
                    'satuan' => strtolower((string) $row['satuan']),
                    'jumlah' => (int) $row['jumlah'],
                ];
            })
            ->values();

        if (in_array($utama, $smallUnits, true) && $rows->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'satuan_lainnya' => 'Satuan utama sudah satuan terkecil, tidak perlu satuan lainnya.',
            ]);
        }

        $allowedKecil = $smallUnits;
        if (in_array($utama, $packagingUnits, true)) {
            $allowedKecil = $smallUnits;
        } elseif (in_array($utama, $containerUnits, true)) {
            $allowedKecil = ['ml', 'unit'];
        }

        $seen = [];
        foreach ($rows as $row) {
            if ($row['satuan'] === $utama) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'satuan_lainnya' => 'Satuan kecil tidak boleh sama dengan satuan utama.',
                ]);
            }
            if (! in_array($row['satuan'], $allowedKecil, true)) {
                if (in_array($utama, $packagingUnits, true)) {
                    $example = strtoupper(implode('/', array_map('strtoupper', $smallUnits)));
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'satuan_lainnya' => "Satuan kecil untuk {$utama} harus {$example}.",
                    ]);
                }
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'satuan_lainnya' => 'Satuan kecil harus lebih kecil dari satuan utama.',
                ]);
            }
            if (isset($seen[$row['satuan']])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'satuan_lainnya' => 'Satuan kecil tidak boleh duplikat.',
                ]);
            }
            $seen[$row['satuan']] = true;
        }

        return $payload;
    }

    private function baseUnits(): array
    {
        return ['tablet', 'kaplet', 'kapsul', 'botol', 'tube', 'ml', 'unit'];
    }

    private function packagingUnits(): array
    {
        return ['strip', 'blister', 'box'];
    }

    public function toggle(Item $item): RedirectResponse
    {
        $this->itemService->toggle($item);

        return redirect()
            ->back()
            ->with('success', $item->is_active ? 'Item diaktifkan.' : 'Item dinonaktifkan.');
    }

    public function destroy(Item $item): RedirectResponse
    {
        $deleted = $this->itemService->deleteOrArchive($item);

        return redirect()
            ->back()
            ->with('success', $deleted ? 'Item dihapus.' : 'Item sudah digunakan atau diperlukan sistem, sehingga dinonaktifkan.');
    }

    public function bulkDelete(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['string', 'distinct', Rule::exists('items', 'id_item')],
        ]);

        $items = Item::whereIn('id_item', $validated['items'])->get();

        [$deletedCount, $archivedCount] = $this->itemService->bulkDeleteOrArchive($items);

        return redirect()
            ->back()
            ->with('success', "Berhasil menghapus {$deletedCount} item dan mengarsipkan {$archivedCount} item.");
    }

    public function bulkToggle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['string', Rule::exists('items', 'id_item')],
            'action' => ['required', Rule::in(['activate', 'deactivate'])],
        ]);

        $items = Item::whereIn('id_item', $validated['items'])->get();
        $isActive = $validated['action'] === 'activate';
        $count = $this->itemService->bulkToggle($items, $isActive);
        $label = $isActive ? 'mengaktifkan' : 'menonaktifkan';

        return redirect()
            ->back()
            ->with('success', "Berhasil {$label} {$count} item.");
    }
}
