@extends('dokter.ui.layout')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Antrian Hari Ini</h1>
        <p class="mt-1 text-sm text-slate-600">
            Daftar pasien yang menunggu pemeriksaan. Ambil dan periksa pasien untuk melanjutkan proses klinis.
        </p>
    </div>

    <div class="mb-4">
        <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.dashboard') }}">
            ← Kembali ke Dashboard
        </a>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50">
                <tr>
                    <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Pasien</th>
                    <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Telepon</th>
                    <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Waktu Daftar</th>
                    <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Status</th>
                    <th class="px-6 py-4 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
                @forelse ($rmes as $rme)
                    @php
                        $pasien = $rme->pasien;
                        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
                        $phone = $pasien?->phone ?? '-';
                        $claimed = $rme->id_dokter !== null;
                        $status = $rme->status_rme ?? 'draft';
                        $isFinal = $status === 'final';
                    @endphp
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="px-6 py-4 whitespace-nowrap">
                            <div class="font-semibold text-slate-900">{{ $displayName }}</div>
                            @if ($pasien?->no_rm)
                                <div class="mt-0.5 text-xs text-slate-500">No RM: {{ $pasien->no_rm }}</div>
                            @endif
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-700">{{ $phone }}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-700">
                            {{ $rme->created_at?->format('H:i') ?? '-' }}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            @if ($isFinal)
                                <span class="inline-flex items-center rounded-full bg-green-100 px-3 py-1.5 text-xs font-semibold text-green-800">
                                    FINAL
                                </span>
                                <div class="mt-1.5 text-xs text-slate-500">Selesai</div>
                            @elseif ($claimed)
                                <span class="inline-flex items-center rounded-full bg-blue-100 px-3 py-1.5 text-xs font-semibold text-blue-800">
                                    CLAIMED
                                </span>
                                <div class="mt-1.5 text-xs text-slate-500">Sedang diperiksa</div>
                            @else
                                <span class="inline-flex items-center rounded-full bg-yellow-100 px-3 py-1.5 text-xs font-semibold text-yellow-800">
                                    DRAFT
                                </span>
                                <div class="mt-1.5 text-xs text-slate-500">Belum diambil dokter</div>
                            @endif
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right">
                            @if ($isFinal)
                                <span class="inline-flex items-center gap-2 rounded-lg bg-slate-100 px-4 py-2.5 text-sm font-semibold text-slate-400 cursor-not-allowed">
                                    <span aria-hidden="true">✓</span>
                                    Selesai
                                </span>
                            @else
                                <a
                                    class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-6 py-3 text-sm font-bold text-white shadow-lg ring-2 ring-blue-600/20 transition-all hover:bg-blue-700 hover:shadow-xl hover:ring-blue-600/30 active:scale-[0.97]"
                                    href="{{ route('dokter.ui.rme.show', $rme) }}"
                                    title="Ambil &amp; Periksa Pasien"
                                >
                                    <span aria-hidden="true" class="text-base">🩺</span>
                                    Ambil &amp; Periksa
                                </a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="px-6 py-12 text-center text-slate-500" colspan="5">
                            <div class="text-sm">Belum ada pasien hari ini.</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
