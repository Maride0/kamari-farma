@extends('dokter.ui.layout')

@section('content')
    @php
        $pasien = $rme->pasien;
        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
        $status = $rme->status_rme ?? 'draft';
        $owned = $rme->id_dokter && $dokter && $rme->id_dokter === $dokter->id_dokter;
        $editable = $status === 'draft' && $owned;
        $dokterName = $rme->dokter?->user?->name ?? $dokter?->user?->name ?? '-';
        $dokterSip = $rme->dokter?->sip ?? $dokter?->sip ?? '-';
        $tglKunjungan = $rme->tgl_kunjungan?->format('d/m/Y') ?? $rme->created_at?->format('d/m/Y') ?? '-';
        $timezone = config('app.timezone');
        $waktuKunjungan = $rme->created_at?->timezone($timezone)->format('H:i') ?? '-';
        $updatedAt = $rme->updated_at?->timezone($timezone)->format('d M Y H:i') ?? '-';
        $selectedIcd10Label = $rme->icd10Code
            ? $rme->icd10Code->code.' - '.$rme->icd10Code->name
            : '';
        $textareaClass = 'mt-3 w-full rounded-lg border border-slate-300 px-4 py-3 text-sm leading-relaxed focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20';
        $inputClass = 'mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20';
        $mutedClass = $editable ? '' : 'bg-slate-50 text-slate-500';
    @endphp

    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Catat Rekam Medis</h1>
            <p class="mt-1 text-sm text-slate-500">RME ID {{ $rme->id_rme }}</p>
        </div>
        <div class="flex items-center gap-3">
            @if ($status === 'final')
                <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold uppercase text-emerald-700 ring-1 ring-emerald-200">
                    FINAL
                </span>
            @else
                <span class="inline-flex items-center rounded-full bg-orange-100 px-3 py-1 text-xs font-semibold uppercase text-orange-700 ring-1 ring-orange-200">
                    DRAFT
                </span>
            @endif
        </div>
    </div>

    <div class="mb-6">
        <a class="text-sm text-slate-600 transition-colors hover:text-slate-900" href="{{ route('dokter.ui.antrian.index') }}">
            ← Kembali ke Rekam Medis
        </a>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Informasi Pemeriksaan</p>
                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <div>
                        <p class="text-xs text-slate-500">No Pemeriksaan</p>
                        <p class="mt-1 font-semibold text-slate-900">{{ $rme->id_rme }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">Tanggal</p>
                        <input
                            type="date"
                            name="tgl_kunjungan"
                            form="rme-draft-form"
                            class="{{ $inputClass }} {{ $mutedClass }}"
                            value="{{ old('tgl_kunjungan', $rme->tgl_kunjungan?->format('Y-m-d')) }}"
                            @if (! $editable) readonly @endif
                        >
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">Waktu</p>
                        <p class="mt-1 font-semibold text-slate-900">{{ $waktuKunjungan }}</p>
                    </div>
                </div>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Informasi Pasien & Dokter</p>
                <div class="mt-4 grid grid-cols-2 gap-x-16 gap-y-10">
                    <div class="space-y-10">
                        <div>
                            <p class="mb-2 text-sm text-slate-600">Nama Pasien</p>
                            <p class="text-sm font-semibold text-slate-900">{{ $displayName }}</p>
                        </div>
                        <div>
                            <p class="mb-2 text-sm text-slate-600">NIK</p>
                            <p class="text-sm font-semibold text-slate-900">{{ $pasien?->nik ?? '-' }}</p>
                        </div>
                        <div>
                            <p class="mb-2 text-sm text-slate-600">Jenis Kelamin</p>
                            <p class="text-sm font-semibold text-slate-900">{{ $pasien?->jenis_kelamin ?? '-' }}</p>
                        </div>
                        <div>
                            <p class="mb-2 text-sm text-slate-600">Alamat</p>
                            <p class="text-sm font-semibold text-slate-900">{{ $pasien?->alamat ?? '-' }}</p>
                        </div>
                    </div>
                    <div class="space-y-10">
                        <div>
                            <p class="mb-2 text-sm text-slate-600">No Rekam Medis</p>
                            <p class="text-sm font-semibold text-slate-900">{{ $pasien?->no_rm ?? '-' }}</p>
                        </div>
                        <div>
                            <p class="mb-2 text-sm text-slate-600">Tanggal Lahir</p>
                            <p class="text-sm font-semibold text-slate-900">
                                {{ $pasien?->tgl_lahir?->format('d/m/Y') ?? '-' }}
                                @if ($pasien?->tgl_lahir)
                                    <span class="text-xs text-slate-500">({{ $pasien->tgl_lahir->age }} th)</span>
                                @endif
                            </p>
                        </div>
                        <div>
                            <p class="mb-2 text-sm text-slate-600">No Handphone</p>
                            <p class="text-sm font-semibold text-slate-900">{{ $pasien?->no_telp ?? '-' }}</p>
                        </div>
                    </div>
                </div>
                <div class="mt-10 grid grid-cols-2 gap-x-16 gap-y-0 border-t border-slate-100 pt-8">
                    <div>
                        <p class="mb-2 text-sm text-slate-600">Nama Dokter</p>
                        <p class="text-sm font-semibold text-slate-900">{{ $dokterName ?? '-' }}</p>
                    </div>
                    <div>
                        <p class="mb-2 text-sm text-slate-600">SIP</p>
                        <p class="text-sm font-semibold text-slate-900">{{ $dokterSip ?? '-' }}</p>
                    </div>
                </div>
            </div>

            <form id="rme-draft-form" method="POST" action="{{ route('dokter.ui.rme.update', $rme) }}" class="space-y-6">
                @csrf
                @method('PUT')

                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-widest text-slate-500">Subjective</p>
                    <label class="mb-2 block text-sm font-semibold text-slate-900">Keluhan utama</label>
                    <textarea
                        name="keluhan"
                        class="{{ $textareaClass }} {{ $mutedClass }}"
                        rows="4"
                        placeholder="Masukkan keluhan pasien..."
                        @if (! $editable) readonly @endif
                    >{{ old('keluhan', $rme->keluhan) }}</textarea>
                    @error('keluhan')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-widest text-slate-500">Objective</p>
                    <label class="mb-2 block text-sm font-semibold text-slate-900">Pemeriksaan</label>
                    <textarea
                        name="pemeriksaan"
                        class="{{ $textareaClass }} {{ $mutedClass }}"
                        rows="4"
                        placeholder="Hasil pemeriksaan fisik dan klinis..."
                        @if (! $editable) readonly @endif
                    >{{ old('pemeriksaan', $rme->pemeriksaan) }}</textarea>
                    @error('pemeriksaan')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror

                    <div class="mt-6">
                        <p class="mb-3 text-xs font-semibold uppercase tracking-widest text-slate-500">Tanda vital</p>
                        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
                            <div>
                                <label class="text-xs text-slate-500">TD</label>
                                <input
                                    type="text"
                                    name="tekanan_darah"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="120/80"
                                    value="{{ old('tekanan_darah', $rme->tekanan_darah) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">Nadi</label>
                                <input
                                    type="number"
                                    name="nadi"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="80"
                                    value="{{ old('nadi', $rme->nadi) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">Suhu</label>
                                <input
                                    type="number"
                                    step="0.1"
                                    name="suhu"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="36.5"
                                    value="{{ old('suhu', $rme->suhu) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">RR</label>
                                <input
                                    type="number"
                                    name="rr"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="20"
                                    value="{{ old('rr', $rme->rr) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">SpO2</label>
                                <input
                                    type="number"
                                    name="spo2"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="98"
                                    value="{{ old('spo2', $rme->spo2) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">BB</label>
                                <input
                                    type="number"
                                    step="0.1"
                                    name="berat_badan"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="65"
                                    value="{{ old('berat_badan', $rme->berat_badan) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">Lingkar Kepala</label>
                                <input
                                    type="number"
                                    step="0.1"
                                    name="lingkar_kepala"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="cm"
                                    value="{{ old('lingkar_kepala', $rme->lingkar_kepala) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">Lingkar Perut</label>
                                <input
                                    type="number"
                                    step="0.1"
                                    name="lingkar_perut"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="cm"
                                    value="{{ old('lingkar_perut', $rme->lingkar_perut) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                        </div>
                    </div>

                    <div class="mt-6">
                        <p class="mb-3 text-xs font-semibold uppercase tracking-widest text-slate-500">Nyeri</p>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="text-xs text-slate-500">Lokasi Nyeri</label>
                                <input
                                    type="text"
                                    name="lokasi_nyeri"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="Lokasi nyeri"
                                    value="{{ old('lokasi_nyeri', $rme->lokasi_nyeri) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                            <div>
                                <label class="text-xs text-slate-500">Skala Nyeri</label>
                                <input
                                    type="number"
                                    name="skala_nyeri"
                                    min="1"
                                    max="10"
                                    class="{{ $inputClass }} {{ $mutedClass }}"
                                    placeholder="1-10"
                                    value="{{ old('skala_nyeri', $rme->skala_nyeri) }}"
                                    @if (! $editable) readonly @endif
                                >
                            </div>
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-widest text-slate-500">Assessment</p>
                    <label class="mb-2 block text-sm font-semibold text-slate-900">Catatan assessment</label>
                    <textarea
                        name="assessment"
                        class="{{ $textareaClass }} {{ $mutedClass }}"
                        rows="4"
                        placeholder="Catatan assessment tambahan..."
                        @if (! $editable) readonly @endif
                    >{{ old('assessment', $rme->assessment) }}</textarea>
                    @error('assessment')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror

                    <p class="mt-4 text-sm text-slate-500">
                        Diagnosis ini menggunakan kode ICD-10 untuk memastikan klasifikasi yang standar dan akurat
                    </p>
                    <label class="mb-2 mt-4 block text-sm font-semibold text-slate-900">Diagnosis Pasien</label>
                    <div class="mt-3">
                        <input
                            type="text"
                            id="icd10_search"
                            list="icd10_list"
                            class="{{ $inputClass }} {{ $mutedClass }}"
                            placeholder="Cari kode atau nama diagnosis"
                            value="{{ old('icd10_search', $selectedIcd10Label) }}"
                            @if (! $editable) readonly @endif
                        >
                        <input
                            type="hidden"
                            name="icd10_code_id"
                            id="icd10_code_id"
                            value="{{ old('icd10_code_id', $rme->icd10_code_id) }}"
                        >
                        <datalist id="icd10_list">
                            @foreach ($icd10Options as $icd10)
                                <option value="{{ $icd10->code }} - {{ $icd10->name }}" data-id="{{ $icd10->id }}"></option>
                            @endforeach
                        </datalist>
                        @error('icd10_code_id')
                            <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <label class="mb-2 mt-6 block text-sm font-semibold text-slate-900">Diagnosis tambahan (opsional)</label>
                    <input
                        type="text"
                        name="diagnosis_text"
                        class="{{ $inputClass }} {{ $mutedClass }}"
                        placeholder="Isi diagnosis jika tidak ada di ICD-10..."
                        value="{{ old('diagnosis_text', $rme->diagnosis_text) }}"
                        @if (! $editable) readonly @endif
                    >
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-widest text-slate-500">Planning</p>
                    <label class="mb-2 block text-sm font-semibold text-slate-900">Rencana tindakan</label>
                    <textarea
                        name="tindakan"
                        class="{{ $textareaClass }} {{ $mutedClass }}"
                        rows="4"
                        placeholder="Rencana tindakan medis..."
                        @if (! $editable) readonly @endif
                    >{{ old('tindakan', $rme->tindakan) }}</textarea>
                    @error('tindakan')
                        <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            </form>
        </div>

        <div class="space-y-6 lg:col-span-1">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Status Pemeriksaan</p>
                <div class="mt-4 space-y-3 text-sm text-slate-700">
                    <div class="flex items-center justify-between">
                        <span class="text-slate-500">Status</span>
                        @if ($status === 'final')
                            <span class="font-semibold text-emerald-600">FINAL</span>
                        @else
                            <span class="font-semibold text-orange-600">DRAFT</span>
                        @endif
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-500">Ditangani</span>
                        <span class="font-semibold text-slate-900">{{ $dokterName }}</span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-500">Terakhir update</span>
                        <span class="font-semibold text-slate-900">{{ $updatedAt }}</span>
                    </div>
                </div>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">E-Resep</p>
                <div class="mt-4 space-y-3">
                    <form method="POST" action="{{ route('dokter.ui.eresep.store-from-rme') }}">
                        @csrf
                        <input type="hidden" name="id_rme" value="{{ $rme->id_rme }}" />
                        <button
                            type="submit"
                            class="inline-flex w-full items-center justify-center rounded-lg bg-slate-900 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-white shadow-sm transition-all hover:bg-slate-800"
                        >
                            Buat / Buka e-Resep
                        </button>
                    </form>
                    <p class="text-xs text-slate-500">e-Resep dapat dibuat sebelum RME difinalkan.</p>
                </div>
            </div>
        </div>
    </div>

    <div class="mt-8 flex flex-wrap items-center justify-between gap-4 border-t border-slate-200 pt-6">
        <div>
            @if ($status === 'draft')
                <form
                    method="POST"
                    action="{{ route('dokter.ui.rme.cancel', $rme) }}"
                    onsubmit="return confirm('Batalkan rekam medis ini? Data akan dihapus permanen.')"
                >
                    @csrf
                    <button
                        type="submit"
                        class="inline-flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm font-semibold text-red-700 shadow-sm transition-all hover:bg-red-100"
                    >
                        Batalkan Rekam Medis
                    </button>
                </form>
            @endif
        </div>
        <div>
            @if ($editable)
                <div class="flex flex-col items-end gap-1">
                    <button
                        type="submit"
                        form="rme-draft-form"
                        class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition-all hover:bg-slate-800"
                    >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path d="M4 4h12l4 4v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/>
                            <path d="M16 22v-8H8v8"/>
                            <path d="M8 4v4h6"/>
                        </svg>
                        Simpan Rekam Medis
                    </button>
                    <p class="text-xs text-slate-500">Perubahan akan disimpan sebagai draft</p>
                </div>
            @endif
        </div>
    </div>

    @if ($editable)
        <div class="mt-6 rounded-lg border border-amber-200 bg-amber-50 px-5 py-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-sm font-semibold text-amber-900">Finalisasi RME</p>
                    <p class="mt-1 text-xs text-amber-700">
                        Setelah difinalisasi, RME tidak dapat diubah lagi. Pastikan semua data sudah lengkap dan benar.
                    </p>
                    @error('rme')
                        <p class="mt-2 text-xs font-semibold text-rose-700">{{ $message }}</p>
                    @enderror
                </div>
                <form
                    method="POST"
                    action="{{ route('dokter.ui.rme.finalize', $rme) }}"
                    id="rme-finalize-form"
                    onsubmit="return confirm('Setelah difinalisasi, data tidak dapat diubah. Lanjutkan?')"
                >
                    @csrf
                    <button
                        type="submit"
                        class="inline-flex items-center gap-2 rounded-lg border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-800 shadow-sm transition-all hover:bg-amber-50"
                    >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path d="M20 6L9 17l-5-5"/>
                        </svg>
                        Finalisasi RME
                    </button>
                </form>
            </div>
        </div>
    @endif

    <script>
        (function () {
            var icdInput = document.getElementById('icd10_search');
            var icdHidden = document.getElementById('icd10_code_id');
            if (!icdInput || !icdHidden) {
                return;
            }
            var list = document.getElementById('icd10_list');
            var optionMap = {};
            if (list) {
                var opts = list.options;
                for (var i = 0; i < opts.length; i++) {
                    optionMap[opts[i].value] = opts[i].getAttribute('data-id');
                }
            }

            function syncIcd10Id() {
                var value = icdInput.value.trim();
                if (!value) {
                    icdHidden.value = '';
                    return;
                }
                if (optionMap[value]) {
                    icdHidden.value = optionMap[value];
                }
            }

            icdInput.addEventListener('input', syncIcd10Id);
            icdInput.addEventListener('change', syncIcd10Id);
        })();
    </script>

    <script>
        (function () {
            var draftForm = document.getElementById('rme-draft-form');
            var finalizeForm = document.getElementById('rme-finalize-form');
            if (!draftForm || !finalizeForm) {
                return;
            }
            finalizeForm.addEventListener('submit', function () {
                finalizeForm.querySelectorAll('input[data-clone]').forEach(function (input) {
                    input.remove();
                });
                var data = new FormData(draftForm);
                data.forEach(function (value, key) {
                    if (key === '_token' || key === '_method') {
                        return;
                    }
                    var hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = key;
                    hidden.value = value;
                    hidden.setAttribute('data-clone', '1');
                    finalizeForm.appendChild(hidden);
                });
            });
        })();
    </script>
@endsection
