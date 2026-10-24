<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold text-slate-900">Master COA</h2>
            <a
                href="{{ route('admin.coa.create') }}"
                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
            >
                Tambah COA
            </a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                @include('shared.coa.filters', ['resetUrl' => route('admin.coa.index')])
            </div>

            <div class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Kode Akun</th>
                                <th class="px-4 py-3">Nama Akun</th>
                                <th class="px-4 py-3">Jenis Akun</th>
                                <th class="px-4 py-3">Header Akun</th>
                                <th class="px-4 py-3">Status</th>
                                <th class="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            @forelse ($coas as $coa)
                                <tr class="text-slate-700">
                                    <td class="px-4 py-3 font-mono text-xs text-slate-500">{{ $coa->kode_akun }}</td>
                                    <td class="px-4 py-3 font-semibold text-slate-900">{{ $coa->nama_akun }}</td>
                                    <td class="px-4 py-3">{{ $tipeOptions[$coa->tipe] ?? $coa->tipe }}</td>
                                    <td class="px-4 py-3">
                                        @if ($coa->header)
                                            {{ $coa->header->code }} — {{ $coa->header->name }}
                                        @else
                                            {{ $coa->header_akun ?: '—' }}
                                            <span class="block text-xs text-amber-700">Belum terhubung ke header</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        @if ($coa->status)
                                            <span class="rounded-full px-2 py-1 text-xs font-semibold {{ $coa->status === 'aktif' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' }}">
                                                {{ $coa->status === 'aktif' ? 'Aktif' : 'Nonaktif' }}
                                            </span>
                                        @else
                                            <span class="text-xs text-slate-400">-</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-2">
                                            <a
                                                href="{{ route('admin.coa.edit', $coa) }}"
                                                class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                            >
                                                Edit
                                            </a>
                                            <form method="POST" action="{{ route('admin.coa.destroy', $coa) }}" onsubmit="return confirm('Hapus COA ini?');">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    type="submit"
                                                    class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                                >
                                                    Hapus
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-6 text-center text-sm text-slate-500">
                                        Tidak ada akun yang sesuai dengan filter.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-slate-200 px-4 py-3">
                    {{ $coas->links() }}
                </div>
            </div>
        </div>
    </div>
</x-admin-layout>
