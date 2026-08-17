<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold text-gray-900">Master COA</h2>
            <a
                href="{{ route('kasir.coa.create') }}"
                class="inline-flex items-center rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-gray-800"
            >
                Tambah COA
            </a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            @if (session('success'))
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                    {{ session('success') }}
                </div>
            @endif

            @if (session('error'))
                <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {{ session('error') }}
                </div>
            @endif

            <div class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <form method="GET" class="grid gap-4 lg:grid-cols-4">
                    <div class="lg:col-span-3">
                        <label class="text-sm font-semibold text-gray-700">Cari</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $search }}"
                            placeholder="Cari kode atau nama akun"
                            class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
                        />
                    </div>
                    <div class="flex items-end">
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="submit"
                                class="inline-flex items-center rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-gray-800"
                            >
                                Terapkan
                            </button>
                            <a
                                href="{{ route('kasir.coa.index') }}"
                                class="inline-flex items-center rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50"
                            >
                                Reset
                            </a>
                        </div>
                    </div>
                </form>
            </div>

            <div class="rounded-2xl border border-gray-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                            <tr>
                                <th class="px-4 py-3">Kode</th>
                                <th class="px-4 py-3">Nama Akun</th>
                                <th class="px-4 py-3">Tipe</th>
                                <th class="px-4 py-3">Status</th>
                                <th class="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @forelse ($coas as $coa)
                                <tr class="text-gray-700">
                                    <td class="px-4 py-3 font-mono text-xs text-gray-500">{{ $coa->kode_akun }}</td>
                                    <td class="px-4 py-3 font-semibold text-gray-900">{{ $coa->nama_akun }}</td>
                                    <td class="px-4 py-3 capitalize">{{ $coa->tipe }}</td>
                                    <td class="px-4 py-3">
                                        @if ($coa->status)
                                            <span class="rounded-full px-2 py-1 text-xs font-semibold {{ $coa->status === 'aktif' ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-200 text-gray-600' }}">
                                                {{ $coa->status === 'aktif' ? 'Aktif' : 'Nonaktif' }}
                                            </span>
                                        @else
                                            <span class="text-xs text-gray-400">-</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-2">
                                            <a
                                                href="{{ route('kasir.coa.edit', $coa) }}"
                                                class="rounded-lg border border-gray-200 px-3 py-1 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                                            >
                                                Edit
                                            </a>
                                            <form method="POST" action="{{ route('kasir.coa.destroy', $coa) }}" onsubmit="return confirm('Hapus COA ini?');">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    class="rounded-lg border border-gray-200 px-3 py-1 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                                                >
                                                    Hapus
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-6 text-center text-sm text-gray-500">
                                        Belum ada COA.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-gray-200 px-4 py-3">
                    {{ $coas->links() }}
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
