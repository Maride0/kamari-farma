@extends('dokter.ui.layout')

@section('content')
    @php
        $status = $eresep->status_eresep ?? 'draft';
        $items = $eresep->items ?? collect();
        $pasien = $eresep->rme?->pasien;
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
        @if ($eresep->rme)
            <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.ui.rme.show', $eresep->rme) }}">
                ← Kembali ke RME
            </a>
        @else
            <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.ui.antrian.index') }}">
                ← Kembali ke Antrian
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
                            value="{{ old('tgl_eresep', $eresep->tgl_eresep?->format('Y-m-d')) }}"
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
                        <p class="mt-1 text-xs text-slate-500">Masukkan ID item yang valid. Baris kosong akan diabaikan.</p>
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
                                                    name="items[{{ $index }}][id_item]"
                                                    value="{{ old("items.$index.id_item", $item->id_item) }}"
                                                    placeholder="Cari nama obat atau ID item"
                                                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                                    data-item-search
                                                />
                                                <div
                                                    class="absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                                                    data-item-results
                                                ></div>
                                            </div>
                                            <div class="text-xs font-medium text-slate-700" data-item-label>
                                                {{ $item->nama_item_snapshot ?? $item->item?->nama_item ?? 'Masukkan ID item' }}
                                            </div>
                                        </div>
                                        @error("items.$index.id_item")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                        <!-- Hidden fields for dosis and aturan_pakai (kept for backend compatibility) -->
                                        <input type="hidden" name="items[{{ $index }}][dosis]" value="{{ old("items.$index.dosis", $item->dosis ?? '') }}" />
                                        <input type="hidden" name="items[{{ $index }}][aturan_pakai]" value="{{ old("items.$index.aturan_pakai", $item->aturan_pakai ?? '') }}" />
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
                                            name="items[{{ $index }}][catatan_item]"
                                            value="{{ old("items.$index.catatan_item", $item->catatan_item) }}"
                                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="Dosis, aturan pakai, dll."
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
                                    <td class="px-6 py-8 text-center text-slate-500" colspan="4">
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
                                <td class="px-6 py-4 text-slate-700">
                                    @if ($item->dosis || $item->aturan_pakai || $item->catatan_item)
                                        <div class="space-y-1 text-sm">
                                            @if ($item->dosis)
                                                <div><span class="font-medium">Dosis:</span> {{ $item->dosis }}</div>
                                            @endif
                                            @if ($item->aturan_pakai)
                                                <div><span class="font-medium">Aturan:</span> {{ $item->aturan_pakai }}</div>
                                            @endif
                                            @if ($item->catatan_item)
                                                <div><span class="font-medium">Catatan:</span> {{ $item->catatan_item }}</div>
                                            @endif
                                        </div>
                                    @else
                                        <span class="text-slate-400">-</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td class="px-6 py-8 text-center text-slate-500" colspan="3">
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
                                name="__NAME__[id_item]"
                                placeholder="Cari nama obat atau ID item"
                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                data-item-search
                            />
                            <div
                                class="absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                                data-item-results
                            ></div>
                        </div>
                        <div class="text-xs font-medium text-slate-500" data-item-label>Masukkan ID item</div>
                    </div>
                    <!-- Hidden fields for dosis and aturan_pakai (kept for backend compatibility) -->
                    <input type="hidden" name="__NAME__[dosis]" value="" />
                    <input type="hidden" name="__NAME__[aturan_pakai]" value="" />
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
                        name="__NAME__[catatan_item]"
                        placeholder="Dosis, aturan pakai, dll."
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
                let index = body ? body.querySelectorAll('input[name*="[id_item]"]').length : 0;
                const searchUrl = "{{ route('dokter.ui.items.search') }}";

                const attachRemoveHandler = (row) => {
                    const button = row.querySelector('.remove-row');
                    if (button) {
                        button.addEventListener('click', () => row.remove());
                    }
                };

                const attachItemSearch = (row) => {
                    const input = row.querySelector('[data-item-search]');
                    const results = row.querySelector('[data-item-results]');
                    const label = row.querySelector('[data-item-label]');

                    if (!input || !results || input.dataset.bound === '1') {
                        return;
                    }

                    input.dataset.bound = '1';
                    let timer = null;

                    const hideResults = () => results.classList.add('hidden');
                    const showResults = () => results.classList.remove('hidden');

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
                            button.dataset.id = item.id_item;
                            button.dataset.name = item.nama_item;
                            button.textContent = `${item.nama_item} (${item.id_item})`;
                            results.appendChild(button);
                        });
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
                        input.value = target.dataset.id || '';
                        if (label) {
                            label.textContent = target.dataset.name || 'Masukkan ID item';
                        }
                        hideResults();
                    });
                };

                if (body) {
                    body.querySelectorAll('tr').forEach((row) => {
                        attachRemoveHandler(row);
                        attachItemSearch(row);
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
                        attachItemSearch(row);
                    });
                }

                if (form) {
                    form.addEventListener('submit', () => {
                        const rows = body ? Array.from(body.querySelectorAll('tr')) : [];
                        rows.forEach((row) => {
                            const idItem = row.querySelector('input[name*="[id_item]"]');
                            const qty = row.querySelector('input[name*="[qty]"]');
                            if (idItem && idItem.value.trim() === '') {
                                row.remove();
                                return;
                            }
                            if (qty && qty.value.trim() === '') {
                                row.remove();
                            }
                        });
                    });
                }
            })();
        </script>
    @endif
@endsection
