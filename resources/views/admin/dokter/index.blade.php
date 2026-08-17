<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold text-slate-800">Dokter</h2>
            <a
                href="{{ route('admin.dokter.create') }}"
                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
            >
                Tambah Dokter
            </a>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[240px] flex-1">
                        <label class="text-sm font-semibold text-slate-700">Cari</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $search }}"
                            placeholder="ID dokter, nama, atau email"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
                        >
                            Terapkan
                        </button>
                        <a
                            href="{{ route('admin.dokter.index') }}"
                            class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            Reset
                        </a>
                    </div>
                </form>
            </div>

            <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-4 py-3">ID Dokter</th>
                            <th class="px-4 py-3">Nama</th>
                            <th class="px-4 py-3">Spesialisasi</th>
                            <th class="px-4 py-3">STR</th>
                            <th class="px-4 py-3">SIP</th>
                            <th class="px-4 py-3">Jadwal</th>
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        @forelse ($dokters as $dokter)
                            <tr class="text-slate-700">
                                <td class="px-4 py-3 font-mono text-xs text-slate-500">{{ $dokter->id_dokter }}</td>
                                <td class="px-4 py-3 font-semibold text-slate-900">
                                    {{ $dokter->user?->name ?? '-' }}
                                    <div class="text-xs text-slate-500">{{ $dokter->user?->email ?? '-' }}</div>
                                </td>
                                <td class="px-4 py-3 capitalize">{{ str_replace('_', ' ', $dokter->spesialisasi) }}</td>
                                <td class="px-4 py-3">{{ $dokter->nomor_str ?? '-' }}</td>
                                <td class="px-4 py-3">{{ $dokter->nomor_izin_praktik ?? '-' }}</td>
                                <td class="px-4 py-3">{{ $dokter->jadwal_praktek ?? '-' }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center justify-end gap-2">
                                        <a
                                            href="{{ route('admin.dokter.edit', $dokter) }}"
                                            class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                        >
                                            Edit
                                        </a>
                                        <form method="POST" action="{{ route('admin.dokter.destroy', $dokter) }}" onsubmit="return confirm('Hapus dokter ini?');">
                                            @csrf
                                            @method('DELETE')
                                            <button
                                                type="submit"
                                                class="rounded-lg border border-red-200 px-3 py-1 text-xs font-semibold text-red-600 hover:bg-red-50"
                                            >
                                                Hapus
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-6 text-center text-sm text-slate-500">Belum ada dokter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div>
                {{ $dokters->links() }}
            </div>
        </div>
    </div>
</x-admin-layout>
