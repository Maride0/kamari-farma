@extends('dokter.ui.layout')

@section('content')
    @php
        $pasien = $rme->pasien;
        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
        $status = $rme->status_rme ?? 'draft';
        $owned = $rme->id_dokter && $rme->id_dokter === $dokter->id_dokter;
        $claimed = $rme->id_dokter !== null;
    @endphp

    <div class="mb-6">
        <h1 class="text-2xl font-bold text-slate-900">Detail RME</h1>
        <div class="mt-2 flex flex-wrap items-center gap-4 text-sm">
            <div>
                <span class="text-slate-600">Pasien:</span>
                <span class="ml-1 font-semibold text-slate-900">{{ $displayName }}</span>
            </div>
            @if ($pasien?->no_rm)
                <div>
                    <span class="text-slate-600">No RM:</span>
                    <span class="ml-1 font-semibold text-slate-900">{{ $pasien->no_rm }}</span>
                </div>
            @endif
            <div>
                <span class="text-slate-600">RME ID:</span>
                <span class="ml-1 font-semibold text-slate-900">{{ $rme->id_rme }}</span>
            </div>
        </div>
    </div>

    <div class="mb-4 flex items-center gap-3">
        @if ($status === 'final')
            <span class="inline-flex items-center rounded-full bg-green-100 px-4 py-1.5 text-sm font-semibold text-green-800">
                FINAL
            </span>
        @elseif ($claimed)
            <span class="inline-flex items-center rounded-full bg-blue-100 px-4 py-1.5 text-sm font-semibold text-blue-800">
                CLAIMED
            </span>
        @else
            <span class="inline-flex items-center rounded-full bg-yellow-100 px-4 py-1.5 text-sm font-semibold text-yellow-800">
                DRAFT
            </span>
        @endif
    </div>

    <div class="mb-6">
        <a class="text-sm text-slate-600 hover:text-slate-900 transition-colors" href="{{ route('dokter.ui.antrian.index') }}">
            ← Kembali ke Antrian
        </a>
    </div>

    <div class="mb-6">
        @if ($status === 'final')
            <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                Selesai (FINAL).
            </div>
        @elseif ($claimed)
            <div class="rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
                Sedang diperiksa.
            </div>
        @else
            <div class="rounded-lg border border-yellow-200 bg-yellow-50 px-4 py-3 text-sm text-yellow-800">
                Auto-claim saat dibuka. Status akan berubah menjadi CLAIMED.
            </div>
        @endif
    </div>

    <div class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <p class="mb-4 text-xs font-semibold uppercase tracking-wide text-slate-500">Informasi Pasien</p>
        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <p class="text-xs text-slate-500">Nama Lengkap</p>
                <p class="mt-1 font-medium text-slate-900">{{ $displayName }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-500">Telepon</p>
                <p class="mt-1 font-medium text-slate-900">{{ $pasien?->phone ?? '-' }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-500">No RM</p>
                <p class="mt-1 font-medium text-slate-900">{{ $pasien?->no_rm ?? '-' }}</p>
            </div>
        </div>
    </div>

    @if ($status === 'draft')
        <form class="space-y-6" method="POST" action="{{ route('dokter.ui.rme.update', $rme) }}">
            @csrf
            @method('PUT')

            <div class="space-y-6">
                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <label class="block text-sm font-semibold text-slate-900">
                        Keluhan
                    </label>
                    <textarea
                        name="keluhan"
                        class="mt-3 w-full rounded-lg border border-slate-300 px-4 py-3 text-sm leading-relaxed focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20 @if (! $owned) bg-slate-50 text-slate-500 @endif"
                        rows="4"
                        placeholder="Masukkan keluhan pasien..."
                        @if (! $owned) readonly @endif
                    >{{ old('keluhan', $rme->keluhan) }}</textarea>
                    @error('keluhan')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <label class="block text-sm font-semibold text-slate-900">
                        Pemeriksaan
                    </label>
                    <textarea
                        name="pemeriksaan"
                        class="mt-3 w-full rounded-lg border border-slate-300 px-4 py-3 text-sm leading-relaxed focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20 @if (! $owned) bg-slate-50 text-slate-500 @endif"
                        rows="4"
                        placeholder="Hasil pemeriksaan fisik dan klinis..."
                        @if (! $owned) readonly @endif
                    >{{ old('pemeriksaan', $rme->pemeriksaan) }}</textarea>
                    @error('pemeriksaan')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <label class="block text-sm font-semibold text-slate-900">
                        Diagnosis
                    </label>
                    <textarea
                        name="diagnosis"
                        class="mt-3 w-full rounded-lg border border-slate-300 px-4 py-3 text-sm leading-relaxed focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20 @if (! $owned) bg-slate-50 text-slate-500 @endif"
                        rows="4"
                        placeholder="Diagnosis berdasarkan pemeriksaan..."
                        @if (! $owned) readonly @endif
                    >{{ old('diagnosis', $rme->diagnosis) }}</textarea>
                    @error('diagnosis')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <label class="block text-sm font-semibold text-slate-900">
                        Tindakan
                    </label>
                    <textarea
                        name="tindakan"
                        class="mt-3 w-full rounded-lg border border-slate-300 px-4 py-3 text-sm leading-relaxed focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20 @if (! $owned) bg-slate-50 text-slate-500 @endif"
                        rows="4"
                        placeholder="Tindakan medis yang dilakukan..."
                        @if (! $owned) readonly @endif
                    >{{ old('tindakan', $rme->tindakan) }}</textarea>
                    @error('tindakan')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <label class="block text-sm font-semibold text-slate-900">
                        Catatan Tambahan
                    </label>
                    <textarea
                        name="catatan_tambahan"
                        class="mt-3 w-full rounded-lg border border-slate-300 px-4 py-3 text-sm leading-relaxed focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20 @if (! $owned) bg-slate-50 text-slate-500 @endif"
                        rows="4"
                        placeholder="Catatan tambahan atau instruksi khusus..."
                        @if (! $owned) readonly @endif
                    >{{ old('catatan_tambahan', $rme->catatan_tambahan) }}</textarea>
                    @error('catatan_tambahan')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            @if ($owned)
                <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-6">
                    <button
                        type="submit"
                        class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition-all hover:bg-slate-800 hover:shadow-md active:scale-[0.98]"
                    >
                        💾 Simpan Perubahan
                    </button>
                    <p class="text-xs text-slate-500">Perubahan akan tersimpan sebagai draft</p>
                </div>
            @endif
        </form>

        @if ($owned)
            <div class="mt-8 border-t border-slate-200 pt-6">
                <form
                    method="POST"
                    action="{{ route('dokter.ui.rme.finalize', $rme) }}"
                    onsubmit="return confirm('⚠️ PERINGATAN: Finalisasi RME tidak dapat dibatalkan.\n\nApakah Anda yakin ingin memfinalisasi RME ini? Pastikan semua data sudah lengkap dan benar.')"
                >
                    @csrf
                    <div class="rounded-lg border-2 border-red-200 bg-red-50 p-4">
                        <div class="flex items-start gap-3">
                            <button
                                type="submit"
                                class="inline-flex items-center gap-2 rounded-lg bg-red-600 px-5 py-2.5 text-sm font-semibold text-white shadow-md ring-2 ring-red-600/20 transition-all hover:bg-red-700 hover:shadow-lg hover:ring-red-600/30 active:scale-[0.98]"
                            >
                                ✓ Finalisasi RME
                            </button>
                            <div class="flex-1">
                                <p class="text-sm font-semibold text-red-900">Finalisasi RME</p>
                                <p class="mt-1 text-xs text-red-700">
                                    Setelah difinalisasi, RME tidak dapat diubah lagi. Pastikan semua data sudah lengkap dan benar sebelum memfinalisasi.
                                </p>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        @endif
    @else
        <div class="space-y-6">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="mb-4 text-sm font-semibold uppercase tracking-wide text-slate-500">Keluhan</h2>
                <p class="whitespace-pre-wrap text-slate-900">{{ $rme->keluhan ?? '-' }}</p>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="mb-4 text-sm font-semibold uppercase tracking-wide text-slate-500">Pemeriksaan</h2>
                <p class="whitespace-pre-wrap text-slate-900">{{ $rme->pemeriksaan ?? '-' }}</p>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="mb-4 text-sm font-semibold uppercase tracking-wide text-slate-500">Diagnosis</h2>
                <p class="whitespace-pre-wrap text-slate-900">{{ $rme->diagnosis ?? '-' }}</p>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="mb-4 text-sm font-semibold uppercase tracking-wide text-slate-500">Tindakan</h2>
                <p class="whitespace-pre-wrap text-slate-900">{{ $rme->tindakan ?? '-' }}</p>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="mb-4 text-sm font-semibold uppercase tracking-wide text-slate-500">Catatan Tambahan</h2>
                <p class="whitespace-pre-wrap text-slate-900">{{ $rme->catatan_tambahan ?? '-' }}</p>
            </div>
        </div>

        <div class="mt-6 flex flex-wrap items-center gap-3">
            @if ($rme->eResep)
                <a
                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition-all hover:bg-slate-50 hover:shadow-md active:scale-[0.98]"
                    href="{{ route('dokter.ui.eresep.show', $rme->eResep) }}"
                >
                    📋 Buka e-Resep
                </a>
            @else
                <form method="POST" action="{{ route('dokter.ui.rme.create-eresep', $rme) }}">
                    @csrf
                    <button
                        type="submit"
                        class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white shadow-sm transition-all hover:bg-slate-800 hover:shadow-md active:scale-[0.98]"
                    >
                        📋 Buat e-Resep
                    </button>
                </form>
            @endif
        </div>
    @endif
@endsection
