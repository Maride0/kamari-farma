@extends('dokter.ui.layout')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Rekam Medis Pasien</h1>
        <p class="mt-1 text-sm text-slate-600">Riwayat RME untuk pasien.</p>
    </div>

    <div class="mb-6">
        <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.ui.pasien.index') }}">
            ← Kembali ke Pasien
        </a>
    </div>

    @php
        $dob = $pasien->tgl_lahir;
        $age = $dob ? $dob->age : null;
    @endphp
    <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <p class="mb-4 text-xs font-semibold uppercase tracking-wide text-slate-500">Data Pasien</p>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div>
                <p class="text-xs text-slate-500">Nama</p>
                <p class="mt-1 font-semibold text-slate-900">{{ $pasien->nama_pasien ?? $pasien->id_pasien ?? '-' }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-500">No RM</p>
                <p class="mt-1 font-medium text-slate-900">{{ $pasien->no_rm ?? '-' }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-500">Jenis Kelamin</p>
                <p class="mt-1 font-medium text-slate-900">{{ $pasien->jenis_kelamin ?? '-' }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-500">Tanggal Lahir</p>
                <p class="mt-1 font-medium text-slate-900">
                    {{ $dob ? $dob->format('d M Y') : '-' }}
                    @if ($age !== null)
                        <span class="text-xs text-slate-500">({{ $age }} th)</span>
                    @endif
                </p>
            </div>
            <div>
                <p class="text-xs text-slate-500">Kontak</p>
                <p class="mt-1 font-medium text-slate-900">{{ $pasien->no_telp ?? '-' }}</p>
            </div>
            <div class="sm:col-span-2 lg:col-span-3">
                <p class="text-xs text-slate-500">Alamat</p>
                <p class="mt-1 font-medium text-slate-900">{{ $pasien->alamat ?? '-' }}</p>
            </div>
        </div>
        <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3">
            <p class="text-xs font-semibold uppercase tracking-wide text-amber-700">Alergi pasien saat ini</p>
            <p class="mt-1 whitespace-pre-line text-sm text-slate-800">{{ $pasien->alergi ?: 'Informasi alergi belum tercatat' }}</p>
        </div>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-5 py-4">
            <p class="text-sm font-semibold text-slate-900">Riwayat RME</p>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse ($pasien->rmes as $rme)
                <div class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-sm font-semibold text-slate-900">{{ $rme->id_rme }}</p>
                        <p class="mt-1 text-xs text-slate-500">
                            Kunjungan: {{ $rme->registered_at?->format('d M Y H:i') ?? $rme->tgl_kunjungan?->format('d M Y') ?? '-' }}
                        </p>
                    </div>
                    <div class="flex items-center gap-3">
                        @if ($rme->status_rme === 'final')
                            <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">
                                FINAL
                            </span>
                        @elseif ($rme->status_rme === 'claimed')
                            <span class="inline-flex items-center rounded-full bg-sky-100 px-3 py-1 text-xs font-semibold text-sky-800">
                                Sedang Diperiksa
                            </span>
                        @else
                            <span class="inline-flex items-center rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">
                                DRAFT
                            </span>
                        @endif
                        <a
                            class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-blue-700"
                            href="{{ route('dokter.ui.rme.show', $rme) }}"
                        >
                            🩺 Buka RME
                        </a>
                    </div>
                </div>
            @empty
                <div class="px-5 py-10 text-center text-sm text-slate-500">
                    Belum ada RME untuk pasien ini.
                </div>
            @endforelse
        </div>
    </div>
@endsection
