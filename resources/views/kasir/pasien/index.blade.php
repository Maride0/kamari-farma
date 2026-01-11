<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-slate-800">Master Pasien</h2>
            <a
                href="{{ route('kasir.pasien.create') }}"
                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
            >
                + Pasien Baru
            </a>
        </div>
    </x-slot>

    <div class="min-h-[calc(100vh-120px)] bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            @if (session('success'))
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                    {{ session('success') }}
                </div>
            @endif

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" class="flex flex-wrap items-end gap-3">
                    <div class="flex-1">
                        <label class="text-sm font-semibold text-slate-700">Cari pasien</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $search }}"
                            placeholder="Nama pasien, no RM, atau no telp"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <button
                        type="submit"
                        class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        Cari
                    </button>
                    <a
                        href="{{ route('kasir.pasien.index') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">ID</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">No RM</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Nama</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Jenis Kelamin</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">No Telp</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            @forelse ($pasiens as $pasien)
                                <tr>
                                    <td class="px-4 py-3 text-xs font-mono text-slate-600">{{ $pasien->id_pasien }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">{{ $pasien->no_rm }}</td>
                                    <td class="px-4 py-3 text-sm font-semibold text-slate-800">{{ $pasien->nama_pasien }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">{{ $pasien->jenis_kelamin }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">{{ $pasien->no_telp ?? '-' }}</td>
                                    <td class="px-4 py-3 text-right">
                                        <a
                                            href="{{ route('kasir.pasien.edit', $pasien) }}"
                                            class="inline-flex items-center rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                        >
                                            Edit
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">
                                        Belum ada data pasien.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-slate-200 px-4 py-3">
                    {{ $pasiens->links() }}
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
