@extends('dokter.ui.layout')

@section('content')
    @php
        $pasienLabel = $pasien ? ($pasien->no_rm ? $pasien->nama_pasien.' ('.$pasien->no_rm.')' : $pasien->nama_pasien) : '';
    @endphp

    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Buat e-Resep</h1>
            <p class="mt-1 text-sm text-slate-600">e-Resep internal dapat dibuat tanpa RME.</p>
        </div>
        <a
            class="inline-flex items-center rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50"
            href="{{ route('dokter.ui.eresep.index') }}"
        >
            Kembali ke daftar
        </a>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-sm font-semibold text-slate-900">Pilih pasien</h2>
        <p class="mt-1 text-xs text-slate-500">Cari pasien untuk membuat e-Resep internal.</p>

        <form method="GET" action="{{ route('dokter.ui.eresep.create') }}" class="mt-4 flex flex-wrap gap-3">
            <div class="relative w-full max-w-lg">
                <input
                    type="text"
                    id="pasien-input"
                    name="pasien_display"
                    value="{{ old('pasien_display', $pasienLabel) }}"
                    placeholder="Nama pasien atau No RM"
                    class="w-full rounded-lg border border-slate-300 px-4 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    autocomplete="off"
                />
                <input type="hidden" name="pasien_id" id="pasien-id" value="{{ $pasien?->id_pasien ?? $pasienId }}" />
                <div
                    id="pasien-results"
                    class="absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                ></div>
            </div>
            <button
                type="submit"
                class="inline-flex items-center justify-center rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50"
            >
                Tampilkan RME
            </button>
        </form>

        @if ($patientNotFound)
            <p class="mt-3 text-xs font-medium text-red-600">Pasien tidak ditemukan. Pilih dari hasil pencarian.</p>
        @endif
    </div>

    @if ($pasien)
        <div class="mt-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Pasien terpilih</h2>
                    <p class="mt-2 text-sm text-slate-700">{{ $pasien->nama_pasien }}</p>
                    <p class="text-xs text-slate-500">No RM: {{ $pasien->no_rm ?? '-' }}</p>
                </div>
                <form method="POST" action="{{ route('dokter.ui.eresep.store-standalone') }}">
                    @csrf
                    <input type="hidden" name="pasien_id" value="{{ $pasien->id_pasien }}" />
                    <button
                        type="submit"
                        class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-slate-800"
                    >
                        Buat e-Resep (tanpa RME)
                    </button>
                </form>
            </div>

            <div class="mt-4">
                <h3 class="text-sm font-semibold text-slate-900">RME aktif</h3>
                <p class="mt-1 text-xs text-slate-500">Jika tersedia, Anda bisa menautkan e-Resep ke RME aktif.</p>

                @if ($activeRmes->isEmpty())
                    <div class="mt-4 rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
                        Tidak ada RME aktif untuk pasien ini.
                        <form method="POST" action="{{ route('dokter.ui.eresep.store-from-pasien') }}" class="mt-4">
                            @csrf
                            <input type="hidden" name="pasien_id" value="{{ $pasien->id_pasien }}" />
                            <button
                                type="submit"
                                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-slate-800"
                            >
                                Buat RME baru
                            </button>
                        </form>
                    </div>
                @else
                    <div class="mt-4 overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">ID RME</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Tanggal</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Status</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Dokter</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Update</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 bg-white">
                                @foreach ($activeRmes as $rme)
                                    @php
                                        $claimedByOther = $rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter;
                                        $statusLabel = $rme->status_rme === 'claimed' ? 'Sedang Diperiksa' : 'DRAFT';
                                    @endphp
                                    <tr class="hover:bg-slate-50 transition-colors">
                                        <td class="px-4 py-3 text-sm text-slate-700">{{ $rme->id_rme }}</td>
                                        <td class="px-4 py-3 text-sm text-slate-700">
                                            {{ $rme->tgl_kunjungan?->format('d M Y') ?? '-' }}
                                            <div class="text-xs text-slate-500">{{ $rme->registered_at?->format('H:i') ?? '' }}</div>
                                        </td>
                                        <td class="px-4 py-3 text-sm">
                                            <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-800">
                                                {{ $statusLabel }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-sm text-slate-700">
                                            {{ $rme->dokter?->user?->name ?? '-' }}
                                        </td>
                                        <td class="px-4 py-3 text-xs text-slate-500">
                                            {{ $rme->updated_at?->format('d M Y H:i') ?? '-' }}
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            @if ($claimedByOther)
                                                <span class="text-xs font-medium text-red-600">Sedang ditangani dokter lain</span>
                                            @else
                                                <form method="POST" action="{{ route('dokter.ui.eresep.store-from-rme') }}">
                                                    @csrf
                                                    <input type="hidden" name="id_rme" value="{{ $rme->id_rme }}" />
                                                    <button
                                                        type="submit"
                                                        class="inline-flex items-center rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-blue-700"
                                                    >
                                                        Gunakan RME ini
                                                    </button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    @endif

    <script>
        (function () {
            const input = document.getElementById('pasien-input');
            const hidden = document.getElementById('pasien-id');
            const results = document.getElementById('pasien-results');
            const searchUrl = "{{ route('dokter.ui.pasien.search') }}";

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
