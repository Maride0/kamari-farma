@extends('dokter.ui.layout')

@section('content')
    <x-ui.page-header title="Dashboard" subtitle="Ringkasan klinis hari ini — {{ $todayLabel }}">
        <x-slot name="actions">
            <x-ui.button tag="a" variant="secondary" href="{{ route('dokter.ui.antrian.index') }}">
                Lihat Antrian
            </x-ui.button>
        </x-slot>
    </x-ui.page-header>

    <div class="mb-6 rounded-xl border border-slate-200 bg-white px-5 py-3 text-sm text-slate-700">
        <span class="font-semibold text-slate-900">Dokter:</span>
        {{ auth()->user()->name ?? '-' }} ({{ auth()->user()->email ?? '-' }})
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Today's Queue</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $todayQueueCount }}</p>
            <p class="mt-2 text-sm text-slate-500">RME draft untuk hari ini</p>
        </x-ui.card>
        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">In Progress</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $inProgressCount }}</p>
            <p class="mt-2 text-sm text-slate-500">Sedang Anda tangani</p>
        </x-ui.card>
        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Completed RME</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $completedCount }}</p>
            <p class="mt-2 text-sm text-slate-500">RME final hari ini</p>
        </x-ui.card>
        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Final e-Prescriptions</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $finalEResepCount }}</p>
            <p class="mt-2 text-sm text-slate-500">e-Resep final hari ini</p>
        </x-ui.card>
    </div>

    <div class="mt-8 grid gap-6 lg:grid-cols-3">
        <x-ui.card class="p-0 lg:col-span-2">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <div>
                    <p class="text-sm font-semibold text-slate-900">Today's Queue</p>
                    <p class="text-xs text-slate-500">Maksimal 8 pasien teratas</p>
                </div>
                <x-ui.button tag="a" variant="ghost" href="{{ route('dokter.ui.antrian.index') }}">Lihat semua</x-ui.button>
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
                                <x-ui.badge variant="success">FINAL</x-ui.badge>
                            @elseif ($status === 'claimed')
                                <x-ui.badge variant="info">Sedang Diperiksa</x-ui.badge>
                            @else
                                <x-ui.badge variant="warning">DRAFT</x-ui.badge>
                            @endif
                            @if ($status === 'draft')
                                <form method="POST" action="{{ route('dokter.ui.rme.claim', $rme) }}">
                                    @csrf
                                    <x-ui.button type="submit">Periksa</x-ui.button>
                                </form>
                            @else
                                <x-ui.button tag="a" href="{{ route('dokter.ui.rme.show', $rme) }}">
                                    🩺 Open RME
                                </x-ui.button>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-10 text-center text-sm text-slate-500">
                        Tidak ada pasien dalam antrian hari ini.
                    </div>
                @endforelse
            </div>
        </x-ui.card>

        <x-ui.card class="p-5">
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
                    <form method="POST" action="{{ route('dokter.ui.rme.claim', $nextPatient) }}">
                        @csrf
                        <x-ui.button type="submit" class="w-full">Periksa</x-ui.button>
                    </form>
                    <x-ui.button tag="a" variant="secondary" href="{{ route('dokter.ui.antrian.index') }}">
                        View Full Queue
                    </x-ui.button>
                </div>
            @else
                <div class="mt-6 rounded-lg border border-dashed border-slate-200 bg-slate-50 px-4 py-6 text-center text-sm text-slate-500">
                    No patients in queue today.
                </div>
            @endif
        </x-ui.card>
    </div>
@endsection
