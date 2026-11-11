@extends('dokter.ui.layout')

@section('content')
    <div class="mb-6">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Rekam Medis</h1>
            <p class="mt-1 text-sm text-slate-600">Daftar riwayat dan pemeriksaan yang sedang berjalan.</p>
        </div>
    </div>

    <form class="mb-6" method="GET" action="{{ route('dokter.ui.rme.index') }}">
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <input
                type="text"
                name="q"
                value="{{ $keyword }}"
                placeholder="Nama pasien / No. handphone / No. RM"
                class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
            />
            <input
                type="date"
                name="tanggal"
                value="{{ $tanggal }}"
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
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Tanggal pemeriksaan</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Nama pasien</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">No. handphone</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">No. rekam medis</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Dokter</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Status</th>
                    <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
                @forelse ($rmes as $rme)
                    @php
                        $pasien = $rme->pasien;
                        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
                        $doctorName = $rme->dokter?->user?->name ?? '-';
                        $status = $rme->status_rme ?? 'draft';
                        $dob = $pasien?->tgl_lahir;
                        $registration = $rme->visitRegistration;
                        $examinationAction = app(\App\Services\RmeService::class)->examinationAction($rme, $dokter);
                    @endphp
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="px-6 py-4 text-sm text-slate-700">
                            <div class="font-medium text-slate-900">
                                {{ $rme->tgl_kunjungan?->format('d M Y') ?? '-' }}
                            </div>
                            <div class="text-xs text-slate-500">{{ $rme->registered_at?->format('H:i') ?? '-' }}</div>
                        </td>
                        <td class="px-6 py-4">
                            <div class="text-sm font-semibold text-slate-900">{{ $displayName }}</div>
                            <div class="text-xs text-slate-500">
                                {{ $dob ? $dob->age.' th' : '-' }}
                            </div>
                        </td>
                        <td class="px-6 py-4 text-sm text-slate-700">{{ $pasien?->no_telp ?? '-' }}</td>
                        <td class="px-6 py-4 text-sm text-slate-700">{{ $pasien?->no_rm ?? '-' }}</td>
                        <td class="px-6 py-4 text-sm text-slate-700">{{ $doctorName }}</td>
                        <td class="px-6 py-4">
                            @if ($status === 'final')
                                <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">FINAL</span>
                            @elseif ($status === 'claimed')
                                <span class="inline-flex items-center rounded-full bg-sky-100 px-3 py-1 text-xs font-semibold text-sky-800">Sedang Diperiksa</span>
                            @elseif ($registration?->queue_status === \App\Models\VisitRegistration::QUEUE_CALLED && $registration->isInOpenSession())
                                <span class="inline-flex items-center rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold text-blue-800">Dipanggil · Mulai dari Antrean</span>
                            @elseif ($registration && ($sessionError = app(\App\Services\DoctorScheduleService::class)->registrationSessionError($registration)) !== null)
                                <span class="inline-flex items-center rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700">{{ match ($sessionError) {
                                    \App\Services\DoctorScheduleService::CONFLICT_MESSAGE => 'Konflik Sesi · Hubungi Admin',
                                    'Sesi praktik belum mulai.' => 'Sesi Belum Mulai',
                                    'Sesi praktik sudah selesai.' => 'Sesi Berakhir',
                                    default => 'Sesi Tidak Tersedia',
                                } }}</span>
                            @else
                                <span class="inline-flex items-center rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">Menunggu Dipanggil</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-right">
                            <div class="flex flex-wrap items-center justify-end gap-2">
                                <a
                                    class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-blue-700"
                                    href="{{ route('dokter.ui.rme.show', $rme) }}"
                                >
                                    Buka
                                </a>
                                @if ($examinationAction === 'continue')
                                    <a
                                        class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-blue-700"
                                        href="{{ route('dokter.ui.rme.show', $rme) }}"
                                    >
                                        Lanjutkan Pemeriksaan
                                    </a>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="px-6 py-10 text-center text-sm text-slate-500" colspan="7">
                            Belum ada data rekam medis.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($rmes->hasPages())
        <div class="mt-6 flex items-center justify-between text-sm text-slate-600">
            <div>
                Menampilkan {{ $rmes->firstItem() }} - {{ $rmes->lastItem() }} dari {{ $rmes->total() }}
            </div>
            <div class="flex items-center gap-2">
                @if ($rmes->onFirstPage())
                    <span class="rounded-lg border border-slate-200 px-3 py-1.5 text-slate-400">Sebelumnya</span>
                @else
                    <a class="rounded-lg border border-slate-200 px-3 py-1.5 hover:bg-slate-50" href="{{ $rmes->previousPageUrl() }}">Sebelumnya</a>
                @endif

                @if ($rmes->hasMorePages())
                    <a class="rounded-lg border border-slate-200 px-3 py-1.5 hover:bg-slate-50" href="{{ $rmes->nextPageUrl() }}">Berikutnya</a>
                @else
                    <span class="rounded-lg border border-slate-200 px-3 py-1.5 text-slate-400">Berikutnya</span>
                @endif
            </div>
        </div>
    @endif
@endsection
