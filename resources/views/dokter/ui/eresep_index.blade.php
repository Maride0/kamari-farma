@extends('dokter.ui.layout')

@section('content')
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">e-Resep</h1>
            <p class="mt-1 text-sm text-slate-600">Daftar e-Resep dokter.</p>
        </div>
        <div class="flex w-full max-w-xl flex-wrap items-center justify-end gap-2">
            <a
                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-slate-800"
                href="{{ route('dokter.ui.eresep.create') }}"
            >
                + Buat e-Resep
            </a>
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
@endsection
