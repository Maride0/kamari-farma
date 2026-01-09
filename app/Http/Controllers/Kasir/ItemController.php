<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kasir\ItemStoreRequest;
use App\Http\Requests\Kasir\ItemUpdateRequest;
use App\Models\Item;
use App\Services\Kasir\ItemService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ItemController extends Controller
{
    public function __construct(private readonly ItemService $itemService)
    {
    }

    public function index(Request $request): View
    {
        $search = $request->input('q');
        $tipeItem = $request->input('tipe_item');
        $isActive = $request->input('is_active');

        $query = Item::query()->with('akunPendapatan');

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

        $items = $query
            ->orderBy('nama_item')
            ->paginate(10)
            ->withQueryString();

        return view('kasir.items.index', compact('items', 'search', 'tipeItem', 'isActive'));
    }

    public function create(): View
    {
        return view('kasir.items.create');
    }

    public function store(ItemStoreRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $this->itemService->create(
            $validated,
            $request->has('is_active'),
            $request->boolean('is_active'),
        );

        return redirect()
            ->route('kasir.items.index')
            ->with('success', 'Item berhasil dibuat.');
    }

    public function edit(Item $item): View
    {
        return view('kasir.items.edit', compact('item'));
    }

    public function update(ItemUpdateRequest $request, Item $item): RedirectResponse
    {
        $validated = $request->validated();
        $this->itemService->update($item, $validated, $request->boolean('is_active'));

        return redirect()
            ->route('kasir.items.index')
            ->with('success', 'Item berhasil diperbarui.');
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
            ->with('success', $deleted ? 'Item dihapus.' : 'Item sudah dipakai transaksi, jadi diarsipkan.');
    }

    public function bulkDelete(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['string', Rule::exists('items', 'id_item')],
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
