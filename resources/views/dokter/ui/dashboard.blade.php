@extends('dokter.ui.layout')

@section('content')
    <div class="mb-8 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Dashboard</h1>
            <p class="mt-1 text-sm text-slate-600">Ringkasan klinis hari ini — {{ $todayLabel }}</p>
        </div>
        <div class="flex items-center gap-3">
            <a
                class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50"
                href="{{ route('dokter.ui.antrian.index') }}"
            >
                Lihat Antrian
            </a>
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Today's Queue</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $todayQueueCount }}</p>
            <p class="mt-2 text-sm text-slate-500">RME draft untuk hari ini</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">In Progress</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $inProgressCount }}</p>
            <p class="mt-2 text-sm text-slate-500">Sedang Anda tangani</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Completed RME</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $completedCount }}</p>
            <p class="mt-2 text-sm text-slate-500">RME final hari ini</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Final e-Prescriptions</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $finalEResepCount }}</p>
            <p class="mt-2 text-sm text-slate-500">e-Resep final hari ini</p>
        </div>
    </div>

    <div class="mt-8 grid gap-6 lg:grid-cols-3">
        <div class="rounded-xl border border-slate-200 bg-white shadow-sm lg:col-span-2">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <div>
                    <p class="text-sm font-semibold text-slate-900">Today's Queue</p>
                    <p class="text-xs text-slate-500">Maksimal 8 pasien teratas</p>
                </div>
                <a class="text-xs font-semibold text-blue-600 hover:text-blue-700" href="{{ route('dokter.ui.antrian.index') }}">
                    Lihat semua
                </a>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($queueItems as $rme)
                    @php
                        $pasien = $rme->pasien;
                        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
                        $status = $rme->status_rme ?? 'draft';
                    @endphp
                    <div class="flex flex-col gap-4 px-5 py-4 transition-colors hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <p class="font-semibold text-slate-900">{{ $displayName }}</p>
                            <div class="mt-1 flex flex-wrap items-center gap-3 text-xs text-slate-500">
                                <span>No RM: {{ $pasien?->no_rm ?? '-' }}</span>
                                <span>Tel: {{ $pasien?->no_telp ?? '-' }}</span>
                                <span>Jam: {{ $rme->created_at?->timezone(config('app.timezone'))->format('H:i') ?? '-' }}</span>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            @if ($status === 'final')
                                <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">
                                    FINAL
                                </span>
                            @elseif ($status === 'claimed')
                                <span class="inline-flex items-center rounded-full bg-sky-100 px-3 py-1 text-xs font-semibold text-sky-800">
                                    CLAIMED
                                </span>
                            @else
                                <span class="inline-flex items-center rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">
                                    DRAFT
                                </span>
                            @endif
                            <a
                                class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-blue-700"
                                href="{{ route('dokter.ui.rme.show', $rme) }}"
                            >
                                🩺 Open RME
                            </a>
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-10 text-center text-sm text-slate-500">
                        Tidak ada pasien dalam antrian hari ini.
                    </div>
                @endforelse
            </div>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm font-semibold text-slate-900">Next Patient</p>
            <p class="mt-1 text-xs text-slate-500">Pasien teratas di antrian hari ini</p>

            @if ($nextPatient)
                @php
                    $pasien = $nextPatient->pasien;
                    $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
                @endphp
                <div class="mt-6 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm text-slate-700">
                    <div class="flex items-center justify-between px-3 py-2">
                        <span class="text-xs text-slate-500">Nama</span>
                        <span class="font-semibold text-slate-900">{{ $displayName }}</span>
                    </div>
                    <div class="flex items-center justify-between px-3 py-2">
                        <span class="text-xs text-slate-500">No RM</span>
                        <span class="font-medium text-slate-900">{{ $pasien?->no_rm ?? '-' }}</span>
                    </div>
                    <div class="flex items-center justify-between px-3 py-2">
                        <span class="text-xs text-slate-500">Telepon</span>
                        <span class="font-medium text-slate-900">{{ $pasien?->no_telp ?? '-' }}</span>
                    </div>
                    <div class="flex items-center justify-between px-3 py-2">
                        <span class="text-xs text-slate-500">Jam Kunjungan</span>
                        <span class="font-medium text-slate-900">{{ $nextPatient->created_at?->timezone(config('app.timezone'))->format('H:i') ?? '-' }}</span>
                    </div>
                </div>
                <div class="mt-6 flex flex-col gap-3">
                    <a
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-slate-800"
                        href="{{ route('dokter.ui.rme.show', $nextPatient) }}"
                    >
                        🩺 Open RME
                    </a>
                    <a
                        class="inline-flex items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50"
                        href="{{ route('dokter.ui.antrian.index') }}"
                    >
                        View Full Queue
                    </a>
                </div>
            @else
                <div class="mt-6 rounded-lg border border-dashed border-slate-200 bg-slate-50 px-4 py-6 text-center text-sm text-slate-500">
                    No patients in queue today.
                </div>
            @endif
        </div>
    </div>
@endsection
