@extends('dokter.ui.layout')

@section('content')
    @php
        $queueNumbers = \App\View\QueueNumber::forRegistrations($rmes->pluck('visitRegistration')->filter());
    @endphp
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Antrian</h1>
        <p class="mt-1 text-sm text-slate-600">
            Daftar pasien yang menunggu pemeriksaan. Periksa pasien untuk melanjutkan proses klinis.
        </p>
    </div>

    <div class="mb-4">
        <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.dashboard') }}">
            ← Kembali ke Dashboard
        </a>
    </div>

    @if ($overdueCount > 0)
        @php
            $oldestDate = $oldestOverdueDate
                ? \Illuminate\Support\Carbon::parse($oldestOverdueDate)->format('d/m/Y')
                : null;
        @endphp
        <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            <span class="font-semibold">⚠️ Overdue:</span>
            {{ $overdueCount }} antrian tertunda
            @if ($oldestDate)
                sejak {{ $oldestDate }}.
            @endif
        </div>
    @endif

    <form class="mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm" method="GET" action="{{ route('dokter.ui.antrian.index') }}">
        <div>
            <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500" for="date_from">Tanggal Mulai</label>
            <input
                class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200"
                id="date_from"
                name="date_from"
                type="date"
                value="{{ $dateFrom }}"
            />
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500" for="date_to">Tanggal Akhir</label>
            <input
                class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200"
                id="date_to"
                name="date_to"
                type="date"
                value="{{ $dateTo }}"
            />
        </div>
        <div class="flex items-center gap-2">
            <button class="inline-flex items-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-700" type="submit">
                Terapkan
            </button>
            <a class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50" href="{{ route('dokter.ui.antrian.index') }}">
                Reset
            </a>
        </div>
    </form>

    <p class="mb-3 text-sm font-semibold text-slate-700">Dokter: {{ auth()->user()->name }}</p>
    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50">
                <tr>
                    <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Tanggal</th>
                    <th class="px-6 py-4 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Antrean / Sesi</th>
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
                        $phone = $pasien?->no_telp ?? '-';
                        $status = $rme->status_rme ?? 'draft';
                        $isFinal = $status === 'final';
                        $isClaimed = $status === 'claimed';
                        $visitDate = $rme->tgl_kunjungan
                            ? \Illuminate\Support\Carbon::parse($rme->tgl_kunjungan)
                            : null;
                        $today = now()->toDateString();
                        $isOverdue = ! $isFinal && $visitDate && $visitDate->toDateString() < $today;
                    @endphp
                    <tr class="hover:bg-slate-50 transition-colors" data-rme-id="{{ $rme->id_rme }}">
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-700">
                            {{ $visitDate?->format('d/m/Y') ?? '-' }}
                        </td>
                        <td class="px-6 py-4 text-sm text-slate-700" data-queue-context>
                            @if ($registration = $rme->visitRegistration)
                                <p class="font-semibold tabular-nums">{{ $queueNumbers->format($registration) }}</p>
                                <p class="mt-1 whitespace-nowrap text-xs text-slate-500">Sesi {{ $registration->session_start_at->format('H:i') }}–{{ $registration->session_end_at->format('H:i') }}@if (! $registration->session_start_at->isSameDay($registration->session_end_at)) (+1 hari)@endif</p>
                                <p class="text-xs text-slate-500">{{ $registration->service_date->format('d-m-Y') }}</p>
                            @else
                                <span class="text-xs text-slate-500">Tanpa registrasi antrean</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            <div class="font-semibold text-slate-900">{{ $displayName }}</div>
                            @if ($pasien?->no_rm)
                                <div class="mt-0.5 text-xs text-slate-500">No RM: {{ $pasien->no_rm }}</div>
                            @endif
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-700">{{ $phone }}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-700">
                            {{ $rme->registered_at?->format('H:i') ?? '-' }}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            @if ($isFinal)
                                <span class="inline-flex items-center rounded-full bg-green-100 px-3 py-1.5 text-xs font-semibold text-green-800">
                                    Selesai
                                </span>
                            @elseif ($isOverdue)
                                <span class="inline-flex items-center rounded-full bg-red-100 px-3 py-1.5 text-xs font-semibold text-red-800">
                                    Overdue
                                </span>
                            @elseif ($isClaimed)
                                <span class="inline-flex items-center rounded-full bg-blue-100 px-3 py-1.5 text-xs font-semibold text-blue-800">
                                    Sedang Diperiksa
                                </span>
                            @else
                                <span class="inline-flex items-center rounded-full bg-amber-100 px-3 py-1.5 text-xs font-semibold text-amber-800">
                                    DRAFT
                                </span>
                            @endif
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right">
                            @if ($isFinal)
                                <span class="inline-flex items-center gap-2 rounded-lg bg-slate-100 px-4 py-2.5 text-sm font-semibold text-slate-400 cursor-not-allowed">
                                    <span aria-hidden="true">✓</span>
                                    Selesai
                                </span>
                            @elseif ($status === 'draft')
                                <form method="POST" action="{{ route('dokter.ui.rme.claim', $rme) }}">
                                    @csrf
                                    <button type="submit" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-6 py-3 text-sm font-bold text-white shadow-lg ring-2 ring-blue-600/20 transition-all hover:bg-blue-700">
                                        Periksa
                                    </button>
                                </form>
                            @else
                                <a
                                    class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-6 py-3 text-sm font-bold text-white shadow-lg ring-2 ring-blue-600/20 transition-all hover:bg-blue-700 hover:shadow-xl hover:ring-blue-600/30 active:scale-[0.97]"
                                    href="{{ route('dokter.ui.rme.show', $rme) }}"
                                    title="Periksa Pasien"
                                >
                                    Periksa
                                </a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="px-6 py-12 text-center text-slate-500" colspan="7">
                            <div class="text-sm">Belum ada pasien di antrian.</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
