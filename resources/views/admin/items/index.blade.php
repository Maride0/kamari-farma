<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold text-slate-900">Items</h2>
            <a
                href="{{ route('admin.items.create') }}"
                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
            >
                Tambah Item
            </a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" class="grid gap-4 lg:grid-cols-5">
                    @if ($sort)
                        <input type="hidden" name="sort" value="{{ $sort }}" />
                    @endif
                    <div class="lg:col-span-2">
                        <label class="text-sm font-semibold text-slate-700">Cari</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $search }}"
                            placeholder="Cari nama item atau ID"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Tipe Item</label>
                        <select
                            name="tipe_item"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Semua</option>
                            <option value="obat" @selected($tipeItem === 'obat')>Obat</option>
                            <option value="jasa" @selected($tipeItem === 'jasa')>Jasa</option>
                            <option value="lainnya" @selected($tipeItem === 'lainnya')>Lainnya</option>
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="satuan-filter">Satuan</label>
                        <select id="satuan-filter" name="satuan_id" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                            <option value="">Semua Satuan</option>
                            @foreach ($satuans as $satuan)
                                <option value="{{ $satuan->id }}" @selected((string) $satuanId === (string) $satuan->id)>{{ $satuan->nama }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Status</label>
                        <select
                            name="is_active"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Semua</option>
                            <option value="1" @selected($isActive === '1')>Aktif</option>
                            <option value="0" @selected($isActive === '0')>Nonaktif</option>
                        </select>
                    </div>
                    <div class="lg:col-span-5 flex flex-wrap items-center gap-2">
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
                        >
                            Terapkan
                        </button>
                        <a
                            href="{{ route('admin.items.index') }}"
                            class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            Reset
                        </a>
                    </div>
                </form>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-white shadow-sm transition-all duration-200 ease-out" data-table-wrap>
                <div
                    class="border-b border-slate-200 bg-slate-50 px-4 transition-all duration-200 ease-out max-h-0 opacity-0 -translate-y-1 overflow-hidden py-0"
                    data-bulk-bar
                >
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="text-sm font-semibold text-slate-700" data-bulk-count>0 terpilih</span>
                        <form method="POST" action="{{ route('admin.items.bulk-delete') }}" data-bulk-delete-form>
                            @csrf
                            <button
                                type="submit"
                                class="inline-flex items-center rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700"
                            >
                                Hapus
                            </button>
                        </form>
                        <form method="POST" action="{{ route('admin.items.bulk-toggle') }}" data-bulk-toggle-form>
                            @csrf
                            <input type="hidden" name="action" value="deactivate" />
                            <button
                                type="submit"
                                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Nonaktifkan
                            </button>
                        </form>
                        <form method="POST" action="{{ route('admin.items.bulk-toggle') }}" data-bulk-toggle-form>
                            @csrf
                            <input type="hidden" name="action" value="activate" />
                            <button
                                type="submit"
                                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Aktifkan
                            </button>
                        </form>
                        <button
                            type="button"
                            class="text-sm font-semibold text-slate-500 hover:text-slate-700"
                            data-bulk-clear
                        >
                            Batal
                        </button>
                    </div>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">
                                    <input
                                        type="checkbox"
                                        class="h-4 w-4 rounded border-slate-300 text-indigo-600"
                                        data-select-all
                                    />
                                </th>
                                <th class="px-4 py-3">ID</th>
                                <th class="px-4 py-3">Nama Item</th>
                                <th class="px-4 py-3">Tipe</th>
                                <th class="px-4 py-3">Satuan</th>
                                <th class="px-4 py-3" aria-sort="{{ $sort === 'price_asc' ? 'ascending' : ($sort === 'price_desc' ? 'descending' : 'none') }}">
                                    <a href="{{ request()->fullUrlWithQuery(['sort' => $sort === 'price_asc' ? 'price_desc' : 'price_asc']) }}" class="inline-flex items-center gap-1 hover:text-slate-700" data-sort-column="price">
                                        Harga
                                        @if (str_starts_with((string) $sort, 'price_'))
                                            <span class="text-[10px]" data-sort-indicator aria-hidden="true">{{ $sort === 'price_asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </a>
                                </th>
                                <th class="px-4 py-3" aria-sort="{{ $sort === 'stock_asc' ? 'ascending' : ($sort === 'stock_desc' ? 'descending' : 'none') }}">
                                    <a href="{{ request()->fullUrlWithQuery(['sort' => $sort === 'stock_asc' ? 'stock_desc' : 'stock_asc']) }}" class="inline-flex items-center gap-1 hover:text-slate-700" data-sort-column="stock">
                                        Stok
                                        @if (str_starts_with((string) $sort, 'stock_'))
                                            <span class="text-[10px]" data-sort-indicator aria-hidden="true">{{ $sort === 'stock_asc' ? '↑' : '↓' }}</span>
                                        @endif
                                    </a>
                                </th>
                                <th class="px-4 py-3">Status</th>
                                <th class="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            @forelse ($items as $item)
                                <tr class="text-slate-700">
                                    <td class="px-4 py-3">
                                        <input
                                            type="checkbox"
                                            class="h-4 w-4 rounded border-slate-300 text-indigo-600"
                                            data-select-item
                                            value="{{ $item->id_item }}"
                                        />
                                    </td>
                                    <td class="px-4 py-3 font-mono text-xs text-slate-500">{{ $item->id_item }}</td>
                                    <td class="px-4 py-3 font-semibold text-slate-900">{{ $item->nama_item }}</td>
                                    <td class="px-4 py-3 capitalize">{{ $item->tipe_item }}</td>
                                    <td class="px-4 py-3">{{ $item->sellingUnitCode() ?? '-' }}</td>
                                    <td class="px-4 py-3">Rp {{ number_format($item->harga_default, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3">@if ($item->tipe_item === 'jasa') - @else {{ $item->stok ?? 0 }} {{ $item->baseUnit()?->satuan?->kode ?? 'unit' }} @endif</td>
                                    <td class="px-4 py-3">
                                        <span class="rounded-full px-2 py-1 text-xs font-semibold {{ $item->is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' }}">
                                            {{ $item->is_active ? 'Aktif' : 'Nonaktif' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-2">
                                            <a
                                                href="{{ route('admin.items.edit', $item) }}"
                                                class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                            >
                                                Edit
                                            </a>
                                            <form method="POST" action="{{ route('admin.items.destroy', $item) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                                >
                                                    Hapus
                                                </button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.items.toggle', $item) }}">
                                                @csrf
                                                <button
                                                    type="submit"
                                                    class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                                >
                                                    {{ $item->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="px-4 py-6 text-center text-sm text-slate-500">
                                        Belum ada item.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-slate-200 px-4 py-3">
                    {{ $items->links() }}
                </div>
            </div>
        </div>
    </div>
</x-admin-layout>

<script>
    (function () {
        const selectAll = document.querySelector('[data-select-all]');
        const itemCheckboxes = document.querySelectorAll('[data-select-item]');
        const bulkBar = document.querySelector('[data-bulk-bar]');
        const bulkCount = document.querySelector('[data-bulk-count]');
        const bulkClear = document.querySelector('[data-bulk-clear]');
        const bulkDeleteForm = document.querySelector('[data-bulk-delete-form]');
        const bulkToggleForms = document.querySelectorAll('[data-bulk-toggle-form]');

        const getSelectedIds = () => Array.from(itemCheckboxes)
            .filter((el) => el.checked)
            .map((el) => el.value);

        const clearSelection = () => {
            itemCheckboxes.forEach((el) => {
                el.checked = false;
            });
            if (selectAll) {
                selectAll.checked = false;
                selectAll.indeterminate = false;
            }
            updateBulkState();
        };

        const fillFormItems = (form, ids) => {
            form.querySelectorAll('input[name="items[]"]').forEach((input) => input.remove());
            ids.forEach((id) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'items[]';
                input.value = id;
                form.appendChild(input);
            });
        };

        const updateBulkState = () => {
            const ids = getSelectedIds();
            if (bulkCount) {
                bulkCount.textContent = `${ids.length} terpilih`;
            }
            if (bulkBar) {
                if (ids.length > 0) {
                    bulkBar.classList.remove('opacity-0', '-translate-y-1', 'max-h-0', 'py-0');
                    bulkBar.classList.add('opacity-100', 'translate-y-0', 'max-h-24', 'py-3');
                } else {
                    bulkBar.classList.add('opacity-0', '-translate-y-1', 'max-h-0', 'py-0');
                    bulkBar.classList.remove('opacity-100', 'translate-y-0', 'max-h-24', 'py-3');
                }
            }
            if (selectAll) {
                selectAll.checked = ids.length > 0 && ids.length === itemCheckboxes.length;
                selectAll.indeterminate = ids.length > 0 && ids.length < itemCheckboxes.length;
            }
        };

        if (selectAll) {
            selectAll.addEventListener('change', () => {
                itemCheckboxes.forEach((el) => {
                    el.checked = selectAll.checked;
                });
                updateBulkState();
            });
        }

        itemCheckboxes.forEach((el) => {
            el.addEventListener('change', updateBulkState);
        });

        if (bulkClear) {
            bulkClear.addEventListener('click', clearSelection);
        }

        if (bulkDeleteForm) {
            bulkDeleteForm.addEventListener('submit', (event) => {
                const ids = getSelectedIds();
                if (ids.length === 0) {
                    event.preventDefault();
                    return;
                }
                if (!confirm(`Hapus ${ids.length} item terpilih?`)) {
                    event.preventDefault();
                    return;
                }
                fillFormItems(bulkDeleteForm, ids);
            });
        }

        bulkToggleForms.forEach((form) => {
            form.addEventListener('submit', (event) => {
                const ids = getSelectedIds();
                if (ids.length === 0) {
                    event.preventDefault();
                    return;
                }
                fillFormItems(form, ids);
            });
        });

        const filterForm = document.querySelector('form[method="GET"]');
        if (filterForm) {
            filterForm.addEventListener('submit', () => {
                clearSelection();
            });
        }

        updateBulkState();
    })();
</script>
