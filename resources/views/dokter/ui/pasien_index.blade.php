@extends('dokter.ui.layout')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Pasien</h1>
        <p class="mt-1 text-sm text-slate-600">Referensi klinis pasien (read-only).</p>
    </div>

    <form class="mb-6" method="GET" action="{{ route('dokter.ui.pasien.index') }}">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <input
                type="text"
                name="q"
                value="{{ $keyword }}"
                placeholder="Cari nama, no RM, ID pasien, atau telepon"
                class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
            />
            <button
                type="submit"
                class="inline-flex items-center justify-center rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-slate-800"
            >
                Cari
            </button>
        </div>
    </form>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50">
                <tr>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Nama</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">No RM</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Gender</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">TTL / Usia</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Kontak</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Alamat</th>
                    <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
                @forelse ($pasiens as $pasien)
                    @php
                        $dob = $pasien->tgl_lahir;
                        $age = $dob ? $dob->age : null;
                    @endphp
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="px-6 py-4 text-sm font-semibold text-slate-900">
                            {{ $pasien->nama_pasien ?? $pasien->id_pasien ?? '-' }}
                        </td>
                        <td class="px-6 py-4 text-sm text-slate-700">{{ $pasien->no_rm ?? '-' }}</td>
                        <td class="px-6 py-4 text-sm text-slate-700">{{ $pasien->jenis_kelamin ?? '-' }}</td>
                        <td class="px-6 py-4 text-sm text-slate-700">
                            {{ $dob ? $dob->format('d M Y') : '-' }}
                            @if ($age !== null)
                                <span class="text-xs text-slate-500">({{ $age }} th)</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-slate-700">{{ $pasien->no_telp ?? '-' }}</td>
                        <td class="px-6 py-4 text-sm text-slate-700">{{ $pasien->alamat ?? '-' }}</td>
                        <td class="px-6 py-4 text-right">
                            <a
                                class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-blue-700"
                                href="{{ route('dokter.ui.pasien.show', $pasien) }}"
                            >
                                Lihat RME
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="px-6 py-10 text-center text-sm text-slate-500" colspan="7">
                            Tidak ada data pasien ditemukan.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($pasiens->hasPages())
        <div class="mt-6 flex items-center justify-between text-sm text-slate-600">
            <div>
                Menampilkan {{ $pasiens->firstItem() }} - {{ $pasiens->lastItem() }} dari {{ $pasiens->total() }}
            </div>
            <div class="flex items-center gap-2">
                @if ($pasiens->onFirstPage())
                    <span class="rounded-lg border border-slate-200 px-3 py-1.5 text-slate-400">Sebelumnya</span>
                @else
                    <a class="rounded-lg border border-slate-200 px-3 py-1.5 hover:bg-slate-50" href="{{ $pasiens->previousPageUrl() }}">Sebelumnya</a>
                @endif

                @if ($pasiens->hasMorePages())
                    <a class="rounded-lg border border-slate-200 px-3 py-1.5 hover:bg-slate-50" href="{{ $pasiens->nextPageUrl() }}">Berikutnya</a>
                @else
                    <span class="rounded-lg border border-slate-200 px-3 py-1.5 text-slate-400">Berikutnya</span>
                @endif
            </div>
        </div>
    @endif
@endsection
