@extends('dokter.ui.layout')

@section('content')
    @php
        $status = $eresep->status_eresep ?? 'draft';
        $items = $eresep->items ?? collect();
        $pasien = $eresep->pasien ?? $eresep->rme?->pasien;
        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
        $isFinal = $status === 'final';
    @endphp

    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">e-Resep</h1>
        <div class="mt-2 flex flex-wrap items-center gap-4 text-sm">
            <div>
                <span class="text-slate-600">Pasien:</span>
                <span class="ml-1 font-semibold text-slate-900">{{ $displayName }}</span>
            </div>
            @if ($pasien?->no_rm)
                <div>
                    <span class="text-slate-600">No RM:</span>
                    <span class="ml-1 font-semibold text-slate-900">{{ $pasien->no_rm }}</span>
                </div>
            @endif
            <div>
                <span class="text-slate-600">e-Resep ID:</span>
                <span class="ml-1 font-semibold text-slate-900">{{ $eresep->id_eresep }}</span>
            </div>
        </div>
    </div>

    <div class="mb-4 flex items-center gap-3">
        @if ($isFinal)
            <span class="inline-flex items-center rounded-full bg-green-100 px-4 py-1.5 text-sm font-semibold text-green-800">
                FINAL
            </span>
        @else
            <span class="inline-flex items-center rounded-full bg-yellow-100 px-4 py-1.5 text-sm font-semibold text-yellow-800">
                DRAFT
            </span>
        @endif
    </div>

    <div class="mb-6">
        @if ($eresep->id_rme)
            <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.ui.rme.show', $eresep->id_rme) }}">
                ← Kembali ke RME
            </a>
        @else
            <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.ui.eresep.index') }}">
                ← Kembali ke Daftar e-Resep
            </a>
        @endif
    </div>

    @if ($isFinal)
        <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Tanggal Resep</p>
                    <p class="mt-2 text-slate-900">{{ $eresep->tgl_eresep?->format('d F Y') ?? '-' }}</p>
                </div>
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Catatan Resep</p>
                    <p class="mt-2 whitespace-pre-wrap text-slate-900">{{ $eresep->catatan ?? '-' }}</p>
                </div>
            </div>
        </div>
    @endif

    @if (!$isFinal)
        <form id="eresep-form" class="space-y-6" method="POST" action="{{ route('dokter.ui.eresep.update', $eresep) }}">
            @csrf
            @method('PUT')

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="block text-sm font-semibold text-slate-900">Tanggal Resep</label>
                        <input
                            type="date"
                            name="tgl_eresep"
                            value="{{ old('tgl_eresep', $eresep->tgl_eresep?->format('Y-m-d') ?? now()->format('Y-m-d')) }}"
                            class="mt-2 w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                        />
                        @error('tgl_eresep')
                            <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-slate-900">Catatan Resep</label>
                        <textarea
                            name="catatan"
                            class="mt-2 w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                            rows="2"
                            placeholder="Catatan tambahan untuk resep..."
                        >{{ old('catatan', $eresep->catatan) }}</textarea>
                        @error('catatan')
                            <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">Daftar Obat</h2>
                        <p class="mt-1 text-xs text-slate-500">Cari obat berdasarkan nama. Baris kosong akan diabaikan.</p>
                    </div>
                    <button
                        type="button"
                        id="add-row"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-sm transition-all hover:bg-slate-50 hover:shadow-md active:scale-[0.98]"
                    >
                        <span>+</span>
                        Tambah Obat
                    </button>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Obat</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Jumlah</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Dosis</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Aturan Pakai</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Catatan</th>
                                <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="items-body" class="divide-y divide-slate-100 bg-white">
                            @forelse ($items as $index => $item)
                                <tr class="hover:bg-slate-50 transition-colors">
                                    <td class="px-6 py-4">
                                        <div class="space-y-2">
                                            <div class="relative">
                                                <input
                                                    type="text"
                                                    name="items[{{ $index }}][nama_item]"
                                                    value="{{ old("items.$index.nama_item", $item->nama_item_snapshot ?? $item->item?->nama_item) }}"
                                                    placeholder="Cari nama obat"
                                                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                                    data-item-input
                                                />
                                                <p class="mt-1 hidden text-xs font-medium text-red-600" data-row-error></p>
                                                <input
                                                    type="hidden"
                                                    name="items[{{ $index }}][id]"
                                                    value="{{ old("items.$index.id", $item->id) }}"
                                                    data-item-row-id
                                                />
                                                <input
                                                    type="hidden"
                                                    name="items[{{ $index }}][id_item]"
                                                    value="{{ old("items.$index.id_item", $item->id_item) }}"
                                                    data-item-id
                                                />
                                                <div
                                                    class="item-results absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                                                ></div>
                                            </div>
                                            <input
                                                type="text"
                                                value="{{ $item->id_item }}"
                                                class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-500"
                                                readonly
                                            />
                                        </div>
                                        @error("items.$index.id_item")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="number"
                                            min="1"
                                            name="items[{{ $index }}][qty]"
                                            value="{{ old("items.$index.qty", $item->qty) }}"
                                            class="w-24 rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="1"
                                        />
                                        @error("items.$index.qty")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="text"
                                            name="items[{{ $index }}][dosis]"
                                            value="{{ old("items.$index.dosis", $item->dosis) }}"
                                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="Dosis"
                                        />
                                        @error("items.$index.dosis")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="text"
                                            name="items[{{ $index }}][aturan_pakai]"
                                            value="{{ old("items.$index.aturan_pakai", $item->aturan_pakai) }}"
                                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="Aturan pakai"
                                        />
                                        @error("items.$index.aturan_pakai")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="text"
                                            name="items[{{ $index }}][catatan_item]"
                                            value="{{ old("items.$index.catatan_item", $item->catatan_item) }}"
                                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="Catatan"
                                        />
                                        @error("items.$index.catatan_item")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4 text-right">
                                        <button
                                            type="button"
                                            class="remove-row inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 transition-all hover:bg-red-100 hover:shadow-sm active:scale-[0.98]"
                                        >
                                            Hapus
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-6 py-8 text-center text-slate-500" colspan="6">
                                        <div class="text-sm">Belum ada obat. Klik "Tambah Obat" untuk menambahkan.</div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-6">
                <button
                    type="submit"
                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition-all hover:bg-slate-50 hover:shadow-md active:scale-[0.98]"
                >
                    💾 Simpan Draft
                </button>
                <p class="text-xs text-slate-500">Perubahan akan tersimpan sebagai draft</p>
            </div>
        </form>

        <div class="mt-6 border-t border-slate-200 pt-6">
            <form
                method="POST"
                action="{{ route('dokter.ui.eresep.finalize', $eresep) }}"
                id="eresep-finalize-form"
                onsubmit="return confirm('⚠️ PERINGATAN: Finalisasi e-Resep tidak dapat dibatalkan.\n\nApakah Anda yakin ingin memfinalisasi e-Resep ini? Pastikan semua obat sudah benar.')"
            >
                @csrf
                <div class="rounded-lg border-2 border-blue-200 bg-blue-50 p-4">
                    <div class="flex items-start gap-3">
                        <button
                            type="submit"
                            class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-6 py-3 text-sm font-bold text-white shadow-lg ring-2 ring-blue-600/20 transition-all hover:bg-blue-700 hover:shadow-xl hover:ring-blue-600/30 active:scale-[0.97]"
                        >
                            ✓ Finalisasi e-Resep
                        </button>
                        <div class="flex-1">
                            <p class="text-sm font-semibold text-blue-900">Finalisasi e-Resep</p>
                            <p class="mt-1 text-xs text-blue-700">
                                Setelah difinalisasi, e-Resep tidak dapat diubah lagi. Pastikan semua obat dan jumlah sudah benar sebelum memfinalisasi.
                            </p>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    @else
        <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-200 px-6 py-4">
                <h2 class="text-sm font-semibold text-slate-900">Daftar Obat</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Obat</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Jumlah</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Satuan</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Dosis</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Aturan Pakai</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Catatan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        @forelse ($items as $item)
                            <tr class="hover:bg-slate-50 transition-colors">
                                <td class="px-6 py-4">
                                    <div class="font-semibold text-slate-900">{{ $item->nama_item_snapshot ?? $item->item?->nama_item ?? '-' }}</div>
                                    <div class="mt-1 text-xs text-slate-500">ID: {{ $item->id_item }}</div>
                                </td>
                                <td class="px-6 py-4 text-slate-700">{{ $item->qty }}</td>
                                <td class="px-6 py-4 text-slate-700">{{ $item->item?->satuan ?? '-' }}</td>
                                <td class="px-6 py-4 text-slate-700">{{ $item->dosis ?? '-' }}</td>
                                <td class="px-6 py-4 text-slate-700">{{ $item->aturan_pakai ?? '-' }}</td>
                                <td class="px-6 py-4 text-slate-700">{{ $item->catatan_item ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td class="px-6 py-8 text-center text-slate-500" colspan="6">
                                    <div class="text-sm">Tidak ada obat dalam resep ini.</div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-6 rounded-lg border border-green-200 bg-green-50 px-5 py-4">
            <div class="flex items-center gap-2">
                <span class="text-green-600">✓</span>
                <p class="text-sm font-semibold text-green-900">e-Resep final. Siap ditarik kasir.</p>
            </div>
        </div>
    @endif

    @if ($status === 'draft')
        <template id="row-template">
            <tr class="hover:bg-slate-50 transition-colors">
                <td class="px-6 py-4">
                    <div class="space-y-2">
                        <div class="relative">
                            <input
                                type="text"
                                name="__NAME__[nama_item]"
                                placeholder="Cari nama obat"
                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                data-item-input
                            />
                            <p class="mt-1 hidden text-xs font-medium text-red-600" data-row-error></p>
                            <input type="hidden" name="__NAME__[id]" value="" data-item-row-id />
                            <input type="hidden" name="__NAME__[id_item]" value="" data-item-id />
                            <div
                                class="item-results absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                            ></div>
                        </div>
                        <input
                            type="text"
                            placeholder="ID Item"
                            class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-500"
                            readonly
                        />
                    </div>
                </td>
                <td class="px-6 py-4">
                    <input
                        type="number"
                        min="1"
                        name="__NAME__[qty]"
                        value="1"
                        placeholder="1"
                        class="w-24 rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4">
                    <input
                        type="text"
                        name="__NAME__[dosis]"
                        placeholder="Dosis"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4">
                    <input
                        type="text"
                        name="__NAME__[aturan_pakai]"
                        placeholder="Aturan pakai"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4">
                    <input
                        type="text"
                        name="__NAME__[catatan_item]"
                        placeholder="Catatan"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4 text-right">
                    <button
                        type="button"
                        class="remove-row inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 transition-all hover:bg-red-100 hover:shadow-sm active:scale-[0.98]"
                    >
                        Hapus
                    </button>
                </td>
            </tr>
        </template>

        <script>
            (function () {
                const form = document.getElementById('eresep-form');
                const body = document.getElementById('items-body');
                const addButton = document.getElementById('add-row');
                const template = document.getElementById('row-template');
                const searchUrl = "{{ route('dokter.ui.items.search') }}";
                const extractIndex = (name) => {
                    const match = name.match(/items\[(\d+)]/);
                    return match ? Number(match[1]) : null;
                };
                const getNextIndex = () => {
                    if (!body) {
                        return 0;
                    }
                    const inputs = body.querySelectorAll('input[name^="items["]');
                    let maxIndex = -1;
                    inputs.forEach((input) => {
                        const idx = extractIndex(input.name || '');
                        if (idx !== null && idx > maxIndex) {
                            maxIndex = idx;
                        }
                    });
                    return maxIndex + 1;
                };
                let index = getNextIndex();

                const attachSearch = (row) => {
                    const input = row.querySelector('[data-item-input]');
                    const hidden = row.querySelector('[data-item-id]');
                    const results = row.querySelector('.item-results');
                    const idDisplay = row.querySelector('input[readonly]');
                    const error = row.querySelector('[data-row-error]');

                    if (!input || !hidden || !results) {
                        return;
                    }

                    let timer = null;

                    const renderResults = (items) => {
                        results.innerHTML = '';
                        if (!items.length) {
                            const empty = document.createElement('div');
                            empty.className = 'px-3 py-2 text-xs text-slate-500';
                            empty.textContent = 'Tidak ada hasil';
                            results.appendChild(empty);
                            return;
                        }

                        items.forEach((item) => {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.className = 'block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50';
                            button.textContent = item.nama_item;
                            button.dataset.id = item.id_item;
                            button.dataset.label = item.nama_item;
                            results.appendChild(button);
                        });
                    };

                    const hideResults = () => {
                        results.classList.add('hidden');
                    };

                    const showResults = () => {
                        results.classList.remove('hidden');
                    };

                    const fetchResults = (query) => {
                        fetch(`${searchUrl}?q=${encodeURIComponent(query)}`)
                            .then((response) => (response.ok ? response.json() : []))
                            .then((payload) => {
                                const items = Array.isArray(payload) ? payload : payload.data || [];
                                renderResults(items);
                                showResults();
                            })
                            .catch(() => {
                                renderResults([]);
                                showResults();
                            });
                    };

                    input.addEventListener('input', () => {
                        hidden.value = '';
                        if (idDisplay) {
                            idDisplay.value = '';
                        }
                        if (error) {
                            error.textContent = '';
                            error.classList.add('hidden');
                        }
                        const query = input.value.trim();
                        if (!query) {
                            results.innerHTML = '';
                            hideResults();
                            return;
                        }
                        if (timer) {
                            clearTimeout(timer);
                        }
                        timer = setTimeout(() => fetchResults(query), 250);
                    });

                    input.addEventListener('focus', () => {
                        if (results.innerHTML.trim()) {
                            showResults();
                        }
                    });

                    input.addEventListener('blur', () => {
                        setTimeout(hideResults, 150);
                    });

                    results.addEventListener('click', (event) => {
                        const target = event.target.closest('button');
                        if (!target) {
                            return;
                        }
                        input.value = target.dataset.label || target.textContent.trim();
                        hidden.value = target.dataset.id || '';
                        if (idDisplay) {
                            idDisplay.value = target.dataset.id || '';
                        }
                        if (error) {
                            error.textContent = '';
                            error.classList.add('hidden');
                        }
                        hideResults();
                    });
                };

                const attachRemoveHandler = (row) => {
                    const button = row.querySelector('.remove-row');
                    if (button) {
                        button.addEventListener('click', () => row.remove());
                    }
                };

                if (body) {
                    body.querySelectorAll('tr').forEach((row) => {
                        attachRemoveHandler(row);
                        attachSearch(row);
                    });
                }

                if (addButton && body && template) {
                    addButton.addEventListener('click', () => {
                        body.querySelectorAll('tr').forEach((row) => {
                            if (!row.querySelector('input')) {
                                row.remove();
                            }
                        });
                        const clone = template.content.cloneNode(true);
                        const row = clone.querySelector('tr');
                        row.innerHTML = row.innerHTML.replaceAll('__NAME__', `items[${index}]`);
                        index += 1;
                        body.appendChild(row);
                        attachRemoveHandler(row);
                        attachSearch(row);
                    });
                }

                if (form) {
                    form.addEventListener('submit', (event) => {
                        const rows = body ? Array.from(body.querySelectorAll('tr')) : [];
                        let hasError = false;
                        rows.forEach((row) => {
                            const idItem = row.querySelector('input[name*="[id_item]"]');
                            const qty = row.querySelector('input[name*="[qty]"]');
                            const name = row.querySelector('input[name*="[nama_item]"]');
                            const dosis = row.querySelector('input[name*="[dosis]"]');
                            const aturan = row.querySelector('input[name*="[aturan_pakai]"]');
                            const catatan = row.querySelector('input[name*="[catatan_item]"]');
                            const error = row.querySelector('[data-row-error]');
                            const hasContent = [name, qty, dosis, aturan, catatan]
                                .some((field) => field && field.value.trim() !== '');
                            if (hasContent && idItem && idItem.value.trim() === '') {
                                hasError = true;
                                if (error) {
                                    error.textContent = 'Pilih obat dari hasil pencarian.';
                                    error.classList.remove('hidden');
                                }
                            } else if (error) {
                                error.textContent = '';
                                error.classList.add('hidden');
                            }
                        });
                        if (hasError) {
                            event.preventDefault();
                        }
                    });
                }
            })();
        </script>

        <script>
            (function () {
                const draftForm = document.getElementById('eresep-form');
                const finalizeForm = document.getElementById('eresep-finalize-form');
                if (!draftForm || !finalizeForm) {
                    return;
                }
                finalizeForm.addEventListener('submit', () => {
                    finalizeForm.querySelectorAll('input[data-clone]').forEach((input) => input.remove());
                    const data = new FormData(draftForm);
                    data.forEach((value, key) => {
                        if (key === '_token' || key === '_method') {
                            return;
                        }
                        const hidden = document.createElement('input');
                        hidden.type = 'hidden';
                        hidden.name = key;
                        hidden.value = value;
                        hidden.setAttribute('data-clone', '1');
                        finalizeForm.appendChild(hidden);
                    });
                });
            })();
        </script>
    @endif
@endsection
