@extends('dokter.ui.layout')

@section('content')
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">e-Resep</h1>
            <p class="mt-1 text-sm text-slate-600">Daftar e-Resep dokter.</p>
        </div>
        <div class="flex w-full max-w-xl flex-wrap items-center justify-end gap-2">
            <button
                type="button"
                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-slate-800"
                data-open-eresep-modal
            >
                + Buat e-Resep
            </button>
            <form method="GET" action="{{ route('dokter.ui.eresep.index') }}" class="flex flex-1 gap-2">
                <input
                    type="text"
                    name="q"
                    value="{{ $keyword }}"
                    placeholder="Cari pasien, No RM, ID e-Resep, atau RME..."
                    class="w-full rounded-lg border border-slate-300 px-4 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                />
                <button
                    type="submit"
                    class="inline-flex items-center justify-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-700"
                >
                    Cari
                </button>
            </form>
        </div>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Tanggal</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Pasien</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">No RM</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">ID e-Resep</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Sumber</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    @forelse ($ereceps as $eresep)
                        <tr class="hover:bg-slate-50 transition-colors">
                            <td class="px-6 py-4 text-sm text-slate-700">
                                {{ $eresep->tgl_eresep?->format('d M Y') ?? '-' }}
                            </td>
                            <td class="px-6 py-4 text-sm font-semibold text-slate-900">
                                {{ $eresep->pasien?->nama_pasien ?? $eresep->pasien?->id_pasien ?? '-' }}
                            </td>
                            <td class="px-6 py-4 text-sm text-slate-700">
                                {{ $eresep->pasien?->no_rm ?? '-' }}
                            </td>
                            <td class="px-6 py-4 text-sm text-slate-700">
                                {{ $eresep->id_eresep }}
                            </td>
                            <td class="px-6 py-4 text-sm">
                                @if ($eresep->status_eresep === 'final')
                                    <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">FINAL</span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">DRAFT</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm text-slate-700">
                                {{ $eresep->source ?? '-' }}
                            </td>
                            <td class="px-6 py-4 text-right">
                                <a
                                    class="inline-flex items-center rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                    href="{{ route('dokter.ui.eresep.show', $eresep) }}"
                                >
                                    Lihat
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td class="px-6 py-8 text-center text-slate-500" colspan="7">
                                <div class="text-sm">Belum ada e-Resep yang tersedia.</div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-6">
        {{ $ereceps->links() }}
    </div>

    <div
        class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 px-4 py-6"
        data-eresep-modal
    >
        <div class="w-full max-w-2xl rounded-2xl bg-white shadow-xl">
            <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
                <div>
                    <h2 class="text-lg font-semibold text-slate-900">Buat e-Resep</h2>
                    <p class="text-xs text-slate-500">Cari pasien untuk melanjutkan.</p>
                </div>
                <button
                    type="button"
                    class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-50"
                    data-close-eresep-modal
                >
                    Tutup
                </button>
            </div>
            <div class="px-6 py-5">
                <form method="GET" action="{{ route('dokter.ui.eresep.create') }}" class="flex flex-wrap gap-3">
                    <div class="relative w-full max-w-lg flex-1">
                        <input
                            type="text"
                            id="pasien-input"
                            name="pasien_display"
                            placeholder="Nama pasien atau No RM"
                            class="w-full rounded-lg border border-slate-300 px-4 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                            autocomplete="off"
                        />
                        <input type="hidden" name="pasien_id" id="pasien-id" />
                        <div
                            id="pasien-results"
                            class="absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                        ></div>
                    </div>
                    <button
                        type="submit"
                        class="inline-flex items-center justify-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-700"
                    >
                        Tampilkan RME
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
        (function () {
            const modal = document.querySelector('[data-eresep-modal]');
            const openButton = document.querySelector('[data-open-eresep-modal]');
            const closeButton = document.querySelector('[data-close-eresep-modal]');
            const input = document.getElementById('pasien-input');
            const hidden = document.getElementById('pasien-id');
            const results = document.getElementById('pasien-results');
            const searchUrl = "{{ route('dokter.ui.pasien.search') }}";

            const toggleModal = (show) => {
                if (!modal) {
                    return;
                }
                modal.classList.toggle('hidden', !show);
                modal.classList.toggle('flex', show);
            };

            if (openButton) {
                openButton.addEventListener('click', () => toggleModal(true));
            }

            if (closeButton) {
                closeButton.addEventListener('click', () => toggleModal(false));
            }

            if (modal) {
                modal.addEventListener('click', (event) => {
                    if (event.target === modal) {
                        toggleModal(false);
                    }
                });
            }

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
                    const label = item.no_rm ? `${item.nama_pasien} (${item.no_rm})` : item.nama_pasien;
                    button.textContent = label;
                    button.dataset.id = item.id_pasien;
                    button.dataset.label = label;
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
                hideResults();
            });
        })();
    </script>
@endsection
