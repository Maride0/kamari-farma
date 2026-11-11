@extends('dokter.ui.layout')

@section('content')
    @php
        $pasien = $rme->pasien;
        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
        $status = $rme->status_rme ?? 'draft';
        $owned = $rme->id_dokter && $dokter && $rme->id_dokter === $dokter->id_dokter;
        $editable = $status === 'claimed' && $owned;
        $dokterName = $rme->dokter?->user?->name ?? $dokter?->user?->name ?? '-';
        $dokterSip = $rme->dokter?->nomor_izin_praktik ?? $dokter?->nomor_izin_praktik ?? '-';
        $tglKunjungan = $rme->registered_at?->format('d/m/Y') ?? $rme->tgl_kunjungan?->format('d/m/Y') ?? '-';
        $timezone = config('app.timezone');
        $waktuKunjungan = $rme->registered_at ? $rme->registered_at->format('H:i:s').' '.config('app.timezone') : 'Jam pendaftaran tidak tercatat';
        $updatedAt = $rme->updated_at?->timezone($timezone)->format('d M Y H:i') ?? '-';
        $selectedIcd10Label = $rme->icd10Code
            ? $rme->icd10Code->code.' - '.$rme->icd10Code->name
            : '';
        $textareaClass = 'mt-3 w-full rounded-lg border border-slate-300 px-4 py-3 text-sm leading-relaxed focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20';
        $inputClass = 'mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20';
        $mutedClass = $editable ? '' : 'bg-slate-50 text-slate-500';
    @endphp

    <x-ui.page-header :title="$editable ? 'Catat Rekam Medis' : 'Detail Rekam Medis'" subtitle="{{ $rme->id_rme }}">
        <x-slot name="actions">
            @if ($status === 'final')
                <x-ui.badge variant="success">FINAL</x-ui.badge>
            @elseif ($status === 'claimed')
                <x-ui.badge variant="info">Sedang Diperiksa</x-ui.badge>
            @else
                <x-ui.badge variant="warning">DRAFT</x-ui.badge>
            @endif
        </x-slot>
    </x-ui.page-header>

    <div class="mb-6">
        <x-ui.button tag="a" variant="ghost" href="{{ route('dokter.ui.rme.index') }}">
            ← Kembali ke Rekam Medis
        </x-ui.button>
    </div>

    @if ($status === 'draft')
        <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            @if ($rme->visitRegistration?->queue_status === \App\Models\VisitRegistration::QUEUE_WAITING)
                <span class="font-semibold">Menunggu Dipanggil.</span>
            @endif
            Pemeriksaan hanya dapat dimulai melalui antrean dokter setelah pasien dipanggil.
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Informasi Pemeriksaan</p>
                @include('dokter.ui.partials.consultation-duration')
                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <div>
                        <p class="text-xs text-slate-500">No Pemeriksaan</p>
                        <p class="mt-1 font-semibold text-slate-900">{{ $rme->id_rme }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-slate-500">Tanggal</p>
                        <p class="mt-1 font-semibold text-slate-900">{{ $tglKunjungan }}</p>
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

            <div class="rounded-xl border border-amber-200 bg-amber-50 p-5" data-patient-allergy>
                <p class="text-sm font-semibold text-amber-800">Alergi Pasien</p>
                <p class="mt-1 whitespace-pre-line text-sm text-slate-800">{{ $pasien?->alergi ?: 'Belum ada alergi yang tercatat.' }}</p>
                @if ($editable)
                    <div class="mt-4">
                        <label for="patient-allergy" class="text-sm font-semibold text-slate-700">Catatan Alergi</label>
                        <textarea id="patient-allergy" name="alergi" form="rme-draft-form" rows="3" maxlength="2000" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">{{ old('alergi', $pasien?->alergi) }}</textarea>
                        @error('alergi') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-2 text-xs text-slate-600">Perubahan akan disimpan bersama rekam medis.</p>
                    </div>
                @endif
            </div>

            @if (filled($rme->visitRegistration?->keluhan_awal))
                <section class="mb-6 rounded-xl border border-slate-200 bg-slate-50 p-5" data-initial-complaint>
                    <h2 class="text-sm font-semibold text-slate-900">Keluhan Awal dari Pendaftaran</h2>
                    <p class="mt-2 whitespace-pre-line text-sm text-slate-800">{{ $rme->visitRegistration->keluhan_awal }}</p>
                    <p class="mt-2 text-xs text-slate-600">Informasi awal dari pendaftaran. Keluhan klinis dicatat dokter pada Subjective di bawah.</p>
                </section>
            @endif

            <form data-numeric-wheel-guard id="rme-draft-form" method="POST" action="{{ route('dokter.ui.rme.update', $rme) }}" class="space-y-6">
                @csrf
                @method('PUT')

                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                    <section class="mb-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm" data-rme-history>
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Riwayat Rekam Medis</p>
                                <p class="mt-1 text-sm text-slate-600">Kunjungan final pasien yang sama, ditampilkan sebagai referensi.</p>
                            </div>
                        </div>

                        <div class="mt-4 space-y-3">
                            @forelse ($medicalHistory as $history)
                                @php
                                    $historyDate = $history->registered_at?->format('d/m/Y')
                                        ?? $history->tgl_kunjungan?->format('d/m/Y')
                                        ?? '-';
                                    $historyDoctor = $history->dokter?->user?->name ?? '-';
                                    $historyDiagnosis = $history->diagnosis
                                        ?: ($history->diagnosis_text ?: ($history->icd10Code?->name ?? '-'));
                                    $historyIcd10 = $history->icd10Code
                                        ? $history->icd10Code->code.' - '.$history->icd10Code->name
                                        : '-';
                                    $historyVitals = collect([
                                        'tekanan_darah' => ['TD', 'mmHg'],
                                        'nadi' => ['Nadi', 'kali/menit'],
                                        'suhu' => ['Suhu', '°C'],
                                        'rr' => ['RR', 'kali/menit'],
                                        'spo2' => ['SpO2', '%'],
                                        'berat_badan' => ['BB', 'kg'],
                                        'lingkar_kepala' => ['Lingkar Kepala', 'cm'],
                                        'lingkar_perut' => ['Lingkar Perut', 'cm'],
                                        'lokasi_nyeri' => ['Lokasi Nyeri', ''],
                                        'skala_nyeri' => ['Skala Nyeri', '/10'],
                                    ])->filter(fn ($definition, $field) => $history->{$field} !== null && trim((string) $history->{$field}) !== '');
                                @endphp
                                <details class="group rounded-lg border border-slate-200 bg-slate-50" data-rme-history-entry="{{ $history->id_rme }}">
                                    <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-sm text-slate-700 [&::-webkit-details-marker]:hidden">
                                        <span class="font-semibold text-slate-900">{{ $historyDate }}</span>
                                        <span>{{ $historyDoctor }}</span>
                                        <span class="text-slate-500">Diagnosis: {{ $historyDiagnosis }}</span>
                                        <span class="ml-auto text-xs font-semibold text-blue-700 group-open:hidden">Lihat Detail</span>
                                        <span class="ml-auto hidden text-xs font-semibold text-blue-700 group-open:inline">Tutup Detail</span>
                                    </summary>
                                    <div class="grid gap-4 border-t border-slate-200 bg-white px-4 py-4 text-sm sm:grid-cols-2">
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Tanggal Kunjungan</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $historyDate }}</p>
                                        </div>
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Dokter</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $historyDoctor }}</p>
                                        </div>
                                        @if ($historyVitals->isNotEmpty())
                                            <div class="rounded-lg border border-slate-100 bg-slate-50 p-3 sm:col-span-2" data-rme-history-vitals>
                                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Tanda Vital</p>
                                                <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-2 text-sm sm:grid-cols-3">
                                                    @foreach ($historyVitals as $field => [$label, $unit])
                                                        <div>
                                                            <dt class="text-xs text-slate-500">{{ $label }}</dt>
                                                            <dd class="font-medium text-slate-800">{{ $history->{$field} }}{{ $unit !== '' ? ' '.$unit : '' }}</dd>
                                                        </div>
                                                    @endforeach
                                                </dl>
                                            </div>
                                        @endif
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Subjective</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $history->keluhan ?: '-' }}</p>
                                        </div>
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Objective</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $history->pemeriksaan ?: '-' }}</p>
                                        </div>
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Assessment</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $history->assessment ?: '-' }}</p>
                                        </div>
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Plan</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $history->tindakan ?: '-' }}</p>
                                        </div>
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Diagnosis</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $historyDiagnosis }}</p>
                                        </div>
                                        <div>
                                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">ICD-10</p>
                                            <p class="mt-1 whitespace-pre-line text-slate-800">{{ $historyIcd10 }}</p>
                                        </div>
                                        @include('dokter.ui.partials.rme-prescription-history', ['history' => $history])
                                    </div>
                                </details>
                            @empty
                                <p class="rounded-lg border border-dashed border-slate-300 px-4 py-5 text-sm text-slate-500">Belum ada riwayat rekam medis final.</p>
                            @endforelse
                        </div>
                    </section>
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
                                    placeholder="kg"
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
                                    value="{{ \App\View\RacikanPresentation::input(old('lingkar_kepala', $rme->lingkar_kepala)) }}"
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
                                    value="{{ \App\View\RacikanPresentation::input(old('lingkar_perut', $rme->lingkar_perut)) }}"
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

                    <label class="mb-2 mt-6 block text-sm font-semibold text-slate-900">Diagnosis tambahan</label>
                    <p class="text-xs text-slate-500">Gunakan kolom ini apabila diagnosis tidak tersedia dalam daftar ICD-10.</p>
                    <input
                        type="text"
                        name="diagnosis_text"
                        class="{{ $inputClass }} {{ $mutedClass }}"
                        placeholder="Isi diagnosis jika tidak ada di ICD-10..."
                        value="{{ old('diagnosis_text', $rme->diagnosis_text) }}"
                        @if (! $editable) readonly @endif
                    >
                </div>

                <div id="planning-section" class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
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


                    <div class="mt-8 border-t border-slate-100 pt-6">
                <div data-structured-services data-discrete-material-units='@json(\App\Services\RmeLayananMaterialService::DISCRETE_MATERIAL_UNIT_CODES)'>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-widest text-slate-500">Tindakan & Layanan Medis</p>
                            <p class="mt-1 text-sm text-slate-600">Catat tindakan, lab, atau imunisasi sebagai jasa layanan.</p>
                            @if ($errors->has('rows.*'))
                                <p class="mt-2 text-xs font-semibold text-rose-600">Periksa kembali data layanan medis yang diinput.</p>
                            @endif
                        </div>
                        @if ($editable)
                            <button
                                type="button"
                                class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                id="btnAddLayanan"
                            >
                                + Tambah Layanan
                            </button>
                        @endif
                    </div>

                    @php
                        $oldJenis = old('layanan_jenis', []);
                        $oldNama = old('layanan_nama', []);
                        $oldQty = old('layanan_qty', []);
                        $oldTarif = old('layanan_tarif', []);
                        $oldItemIds = old('layanan_item_id', []);
                        $oldCatatan = old('layanan_catatan', []);
                        $oldIds = old('layanan_id', []);
                        $oldKeys = old('layanan_key', []);
                        $oldMaterials = old('layanan_materials', []);
                        $formatClinicalQty = static function ($value): string {
                            if (! is_numeric($value)) {
                                return (string) $value;
                            }

                            $formatted = number_format((float) $value, 3, '.', '');
                            $formatted = rtrim(rtrim($formatted, '0'), '.');

                            return $formatted !== '' ? $formatted : '0';
                        };
                        $layananRows = [];

                        if (! empty($oldJenis)) {
                            foreach ($oldJenis as $idx => $jenis) {
                                $layananRows[] = [
                                    'id' => $oldIds[$idx] ?? null,
                                    'form_key' => $oldKeys[$idx] ?? (($oldIds[$idx] ?? null) ? 'existing_'.(int) $oldIds[$idx] : 'tmp_old_'.$idx),
                                    'jenis' => $jenis,
                                    'nama' => $oldNama[$idx] ?? '',
                                    'item_id' => $oldItemIds[$idx] ?? '',
                                    'qty' => $oldQty[$idx] ?? 1,
                                    'tarif' => $oldTarif[$idx] ?? 0,
                                    'catatan' => $oldCatatan[$idx] ?? '',
                                    'materials' => $oldMaterials[$oldKeys[$idx] ?? (($oldIds[$idx] ?? null) ? 'existing_'.(int) $oldIds[$idx] : 'tmp_old_'.$idx)] ?? [],
                                ];
                            }
                        } else {
                            foreach ($rme->layanan as $row) {
                                $layananRows[] = [
                                    'id' => $row->id,
                                    'form_key' => 'existing_'.$row->id,
                                    'jenis' => $row->jenis_layanan,
                                    'nama' => $row->nama_layanan,
                                    'item_id' => $row->id_item,
                                    'qty' => $row->qty,
                                    'tarif' => $row->tarif,
                                    'catatan' => $row->catatan,
                                    'materials' => $row->materials->map(fn ($material) => [
                                        'id_item' => $material->id_item,
                                        'nama_item_snapshot' => $material->nama_item_snapshot,
                                        'qty' => $material->qty,
                                        'satuan_snapshot' => $material->satuan_snapshot,
                                        'catatan' => $material->catatan,
                                    ])->all(),
                                ];
                            }
                        }
                    @endphp

                    <div class="mt-4 overflow-x-auto rounded-lg border border-slate-200">
                        @if ($editable)
                            <input type="hidden" name="layanan_form_present" value="1">
                        @endif
                        <table class="w-full table-fixed text-sm">
                            <colgroup>
                                <col class="w-24">
                                <col class="w-auto max-w-[320px]">
                                <col class="w-20">
                                <col class="w-56">
                                @if ($editable)
                                    <col class="w-20">
                                @endif
                            </colgroup>
                            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                                <tr>
                                    <th class="px-3 py-2">Jenis</th>
                                    <th class="px-3 py-2 w-[280px]">Layanan</th>
                                    <th class="px-3 py-2 text-center">Qty</th>
                                    <th class="px-3 py-2">Catatan</th>
                                    @if ($editable)
                                        <th class="px-3 py-2 text-right">Aksi</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100" id="layananRows">
                                @forelse ($layananRows as $row)
                                    <tr class="layanan-row" data-service-key="{{ $row['form_key'] }}" data-service-item-id="{{ $row['item_id'] }}">
                                        @if ($editable)
                                            <td class="px-3 py-2">
                                                <input type="hidden" name="layanan_id[]" value="{{ $row['id'] }}">
                                                <input type="hidden" name="layanan_key[]" value="{{ $row['form_key'] }}">
                                                <select name="layanan_jenis[]" class="w-full rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700">
                                                    <option value="">Pilih jenis</option>
                                                    <option value="tindakan" @selected($row['jenis'] === 'tindakan')>Tindakan</option>
                                                    <option value="lab" @selected($row['jenis'] === 'lab')>Lab</option>
                                                    <option value="imunisasi" @selected($row['jenis'] === 'imunisasi')>Imunisasi</option>
                                                </select>
                                            </td>
                                            <td class="px-3 py-2">
                                                <div class="space-y-1">
                                                    <input type="hidden" name="layanan_nama[]" value="{{ $row['nama'] }}">
                                                    <input type="hidden" name="layanan_tarif[]" value="{{ $row['tarif'] }}">
                                                    <div class="max-w-[320px] truncate">
                                                        <select name="layanan_item_id[]" class="w-full truncate rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700" data-layanan-preset data-current-nama="{{ $row['nama'] }}" data-current-id="{{ $row['item_id'] }}">
                                                            <option value="">Pilih layanan</option>
                                                        </select>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-3 py-2 text-center">
                                                <input type="number" name="layanan_qty[]" min="1" step="1" value="{{ $formatClinicalQty($row['qty']) }}" class="w-16 rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700 text-center">
                                            </td>
                                            <td class="px-3 py-2">
                                                <input type="text" name="layanan_catatan[]" value="{{ $row['catatan'] }}" class="w-full rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700" placeholder="Catatan (opsional)">
                                            </td>
                                            <td class="px-3 py-2 text-right">
                                                <button type="button" class="rounded-md border border-rose-200 px-2 py-1 text-xs font-semibold text-rose-600 hover:bg-rose-50" data-layanan-remove>Hapus</button>
                                            </td>
                                        @else
                                            <td class="px-3 py-2 uppercase text-xs font-semibold text-slate-600">{{ $row['jenis'] }}</td>
                                            <td class="px-3 py-2 text-slate-900">{{ $row['nama'] }}</td>
                                            <td class="px-3 py-2 text-center text-slate-700">{{ \App\View\RacikanPresentation::number($row['qty']) }}</td>
                                            <td class="px-3 py-2 text-slate-600">{{ $row['catatan'] ?: '-' }}</td>
                                        @endif
                                    </tr>
                                    <tr class="bg-slate-50/70" data-service-materials data-service-key="{{ $row['form_key'] }}">
                                        <td colspan="{{ $editable ? 5 : 4 }}" class="px-6 py-3">
                                            <div class="rounded-lg border border-slate-200 bg-white p-3" data-material-editor data-material-key="{{ $row['form_key'] }}" data-material-next-index="{{ count($row['materials']) }}">
                                                @if ($editable)
                                                    <input type="hidden" name="layanan_material_group_keys[]" value="{{ $row['form_key'] }}" data-material-group-key>
                                                @endif
                                                <p class="text-xs text-slate-500 {{ $row['item_id'] ? 'hidden' : '' }}" data-material-hint>Pilih layanan terlebih dahulu.</p>
                                                <div data-material-controls class="{{ $row['item_id'] ? '' : 'hidden' }}">
                                                        <div class="flex flex-wrap items-start justify-between gap-2">
                                                            <div>
                                                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-600">Bahan/Alat Habis Pakai</p>
                                                                <p class="mt-1 text-xs text-slate-500">{{ $editable ? 'Bahan akan disimpan bersama layanan saat RME disimpan.' : 'Bahan/alat yang tercatat pada layanan ini.' }}</p>
                                                                @if ($errors->has('layanan_materials') || $errors->has('layanan_materials.*'))
                                                                    <p class="mt-2 text-xs font-semibold text-rose-600">Periksa kembali bahan/alat habis pakai yang diinput.</p>
                                                                @endif
                                                            </div>
                                                            @if ($editable)
                                                                <button type="button" class="rounded-md border border-slate-200 px-2 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50" data-material-add>+ Tambah Bahan</button>
                                                            @endif
                                                        </div>
                                                        <div class="mt-3 space-y-2" data-material-rows>
                                                            @if (empty($row['materials']))
                                                                @if ($row['item_id'])
                                                                    <p class="text-xs text-slate-500" data-material-empty>Belum ada bahan/alat habis pakai.</p>
                                                                @endif
                                                            @else
                                                                @foreach ($row['materials'] as $materialIndex => $material)
                                                                <div class="grid gap-2 sm:grid-cols-[minmax(0,2fr)_110px_minmax(0,2fr)_auto]" data-material-row>
                                                                    <select name="layanan_materials[{{ $row['form_key'] }}][{{ $materialIndex }}][id_item]" data-material-item data-current-id="{{ $material['id_item'] }}" data-current-name="{{ $material['nama_item_snapshot'] ?? '' }}" data-current-unit="{{ $material['satuan_snapshot'] ?? '' }}" class="rounded-md border border-slate-200 px-2 py-1.5 text-xs" @disabled(! $editable)>
                                                                        <option value="{{ $material['id_item'] }}" selected>{{ $material['nama_item_snapshot'] ?? $material['id_item'] }}</option>
                                                                    </select>
                                                                    <input type="number" name="layanan_materials[{{ $row['form_key'] }}][{{ $materialIndex }}][qty]" value="{{ $formatClinicalQty($material['qty']) }}" min="{{ \App\Services\RmeLayananMaterialService::isDiscreteUnit($material['satuan_snapshot'] ?? null) ? '1' : '0.001' }}" step="{{ \App\Services\RmeLayananMaterialService::isDiscreteUnit($material['satuan_snapshot'] ?? null) ? '1' : '0.001' }}" data-material-qty class="rounded-md border border-slate-200 px-2 py-1.5 text-xs" @readonly(! $editable)>
                                                                    <span class="inline-flex items-center rounded-md border border-slate-200 bg-slate-50 px-2 py-1.5 text-xs font-semibold uppercase text-slate-600" data-material-unit>{{ $material['satuan_snapshot'] ?? '' }}</span>
                                                                    <input type="text" name="layanan_materials[{{ $row['form_key'] }}][{{ $materialIndex }}][catatan]" value="{{ $material['catatan'] ?? '' }}" placeholder="Catatan (opsional)" class="rounded-md border border-slate-200 px-2 py-1.5 text-xs" @readonly(! $editable)>
                                                                    @if ($editable)
                                                                        <button type="button" class="rounded-md border border-rose-200 px-2 py-1 text-xs font-semibold text-rose-600 hover:bg-rose-50" data-material-remove>Hapus</button>
                                                                    @endif
                                                                </div>
                                                                @endforeach
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                        </td>
                                    </tr>
                                @empty
                                    @if (! $editable)
                                        <tr>
                                            <td colspan="4" class="px-3 py-6 text-center text-xs text-slate-500">Belum ada layanan.</td>
                                        </tr>
                                    @endif
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                    </div>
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
                        @elseif ($status === 'claimed')
                            <span class="font-semibold text-sky-600">Sedang Diperiksa</span>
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
                    @if ($editable)
                        <button type="submit" form="rme-draft-form" name="open_prescription" value="1" class="w-full rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Buat / Buka e-Resep</button>
                    @elseif ($owned && $rme->eResep?->status_eresep === 'final')
                        <a href="{{ route('dokter.ui.eresep.show', $rme->eResep) }}" class="text-sm font-semibold">Buka e-Resep</a>
                    @endif
                    <p class="text-xs text-slate-500">e-Resep dapat dibuat sebelum RME difinalkan.</p>
                </div>
            </div>
        </div>
    </div>

    <div class="mt-8 flex flex-wrap items-center justify-between gap-4 border-t border-slate-200 pt-6">
        <div></div>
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
                    <p class="text-xs text-slate-500">Perubahan disimpan pada RME yang sedang ditangani</p>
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
            var materialEndpoint = "{{ route('dokter.ui.items.materials') }}";

            function escapeHtml(value) {
                return String(value)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            }

            function loadMaterialItems(select) {
                if (!select || select.disabled) {
                    return;
                }
                var currentId = select.getAttribute('data-current-id') || select.value;
                var currentName = select.getAttribute('data-current-name') || '';
                var currentUnit = select.getAttribute('data-current-unit') || '';
                fetch(materialEndpoint, { headers: { 'Accept': 'application/json' } })
                    .then(function (response) {
                        if (!response.ok) throw new Error('Material options request failed');
                        return response.json();
                    })
                    .then(function (items) {
                        var eligibleItems = Array.isArray(items) ? items : [];
                        var options = '<option value="">' + (eligibleItems.length ? 'Pilih bahan/barang' : 'Tidak ada bahan/barang aktif') + '</option>';
                        var found = false;
                        eligibleItems.forEach(function (item) {
                            var selected = currentId && currentId === item.id_item ? ' selected' : '';
                            if (selected) {
                                found = true;
                            }
                            options += '<option value="' + escapeHtml(item.id_item) + '" data-unit="' + escapeHtml(item.satuan || '') + '"' + selected + '>' + escapeHtml(item.nama_item) + '</option>';
                        });
                        if (currentId && !found && currentName) {
                            options += '<option value="' + escapeHtml(currentId) + '" data-unit="' + escapeHtml(currentUnit) + '" selected>' + escapeHtml(currentName) + '</option>';
                        }
                        select.innerHTML = options;
                        updateMaterialUnit(select);
                    })
                    .catch(function () {
                        var currentId = select.getAttribute('data-current-id');
                        var currentName = select.getAttribute('data-current-name');
                        var currentUnit = select.getAttribute('data-current-unit') || '';
                        select.innerHTML = '<option value="">Bahan tidak dapat dimuat</option>';
                        if (currentId && currentName) {
                            select.innerHTML += '<option value="' + escapeHtml(currentId) + '" data-unit="' + escapeHtml(currentUnit) + '" selected>' + escapeHtml(currentName) + '</option>';
                        }
                        updateMaterialUnit(select);
                    });
            }

            function updateMaterialUnit(select) {
                var row = select && select.closest('[data-material-row]');
                var display = row && row.querySelector('[data-material-unit]');
                var option = select.options[select.selectedIndex];
                var unitCode = option ? (option.getAttribute('data-unit') || '') : '';
                if (display) display.textContent = unitCode;
                var quantity = row && row.querySelector('[data-material-qty]');
                var serviceSection = row && row.closest('[data-structured-services]');
                var discreteUnits = JSON.parse(serviceSection?.getAttribute('data-discrete-material-units') || '[]');
                var discrete = discreteUnits.includes(String(unitCode).trim().toLowerCase());
                if (quantity) {
                    quantity.step = discrete ? '1' : '0.001';
                    quantity.min = discrete ? '1' : '0.001';
                }
            }

            window.KamariRmeMaterialUi = {
                loadItems: loadMaterialItems,
                updateUnit: updateMaterialUnit,
            };
        })();
    </script>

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
            var rowsContainer = document.getElementById('layananRows');
            var addButton = document.getElementById('btnAddLayanan');
            var jasaEndpoint = "{{ route('dokter.ui.items.jasa') }}";
            if (!rowsContainer) {
                if (!rowsContainer) {
                    console.warn('Tbody layanan tidak ditemukan: #layananRows');
                }
                return;
            }

            var jasaCache = {};

            function fetchJasaItems(jenis) {
                if (!jenis) {
                    return Promise.resolve([]);
                }
                if (jasaCache[jenis]) {
                    return Promise.resolve(jasaCache[jenis]);
                }
                var url = jasaEndpoint + '?jenis=' + encodeURIComponent(jenis);
                return fetch(url, { headers: { 'Accept': 'application/json' } })
                    .then(function (response) { return response.ok ? response.json() : []; })
                    .then(function (items) {
                        jasaCache[jenis] = Array.isArray(items) ? items : [];
                        return jasaCache[jenis];
                    })
                    .catch(function () { return []; });
            }

            function buildPresetOptions(select, jenis, currentValue, currentName) {
                if (!jenis) {
                    select.innerHTML = '<option value="">Pilih jenis dulu</option>';
                    select.disabled = true;
                    syncMaterialAvailability(select.closest('.layanan-row'), false);
                    return;
                }
                select.disabled = false;
                select.innerHTML = '<option value="">Pilih layanan</option>';
                syncMaterialAvailability(select.closest('.layanan-row'), false);
                if (!jenis) {
                    return;
                }
                fetchJasaItems(jenis).then(function (items) {
                    items.forEach(function (item) {
                        var option = document.createElement('option');
                        option.value = item.id_item;
                        option.textContent = item.nama_item;
                        option.setAttribute('data-nama', item.nama_item);
                        option.setAttribute('data-tarif', item.harga_default);
                        if (currentValue && currentValue === item.id_item) {
                            option.selected = true;
                        } else if (!currentValue && currentName && currentName === item.nama_item) {
                            option.selected = true;
                        }
                        select.appendChild(option);
                    });
                    syncMaterialAvailability(select.closest('.layanan-row'), false);
                });
            }

            function syncMaterialAvailability(serviceRow, clearOnChange) {
                if (!serviceRow) return;
                var preset = serviceRow.querySelector('[data-layanan-preset]');
                var materialRow = serviceRow.nextElementSibling;
                var editor = materialRow && materialRow.querySelector('[data-material-editor]');
                if (!preset || !editor) return;

                var selectedId = preset.value || '';
                var previousId = serviceRow.getAttribute('data-last-service-id') || '';
                var changed = previousId !== selectedId;
                var controls = editor.querySelector('[data-material-controls]');
                var hint = editor.querySelector('[data-material-hint]');
                var rows = editor.querySelector('[data-material-rows]');

                if (clearOnChange && changed && rows) {
                    rows.innerHTML = selectedId ? '<p class="text-xs text-slate-500" data-material-empty>Belum ada bahan/alat habis pakai.</p>' : '';
                    editor.setAttribute('data-material-next-index', '0');
                }

                serviceRow.setAttribute('data-last-service-id', selectedId);
                if (controls) controls.classList.toggle('hidden', !selectedId);
                if (hint) hint.classList.toggle('hidden', !!selectedId);
                if (controls) controls.querySelectorAll('input, select, button').forEach(function (field) { field.disabled = !selectedId; });
            }

            function bindRow(row) {
                var jenisSelect = row.querySelector('select[name="layanan_jenis[]"]');
                var presetSelect = row.querySelector('[data-layanan-preset]');
                var namaInput = row.querySelector('input[name="layanan_nama[]"]');
                var tarifInput = row.querySelector('input[name="layanan_tarif[]"]');
                if (presetSelect && jenisSelect) {
                    var currentName = presetSelect.getAttribute('data-current-nama');
                    var currentId = presetSelect.getAttribute('data-current-id');
                    buildPresetOptions(presetSelect, jenisSelect.value, currentId, currentName);
                    row.setAttribute('data-last-service-id', currentId || '');
                    jenisSelect.addEventListener('change', function () {
                        buildPresetOptions(presetSelect, jenisSelect.value);
                        presetSelect.value = '';
                        presetSelect.removeAttribute('data-current-nama');
                        presetSelect.removeAttribute('data-current-id');
                        if (namaInput) {
                            namaInput.value = '';
                        }
                        if (tarifInput) {
                            tarifInput.value = '';
                        }
                        syncMaterialAvailability(row, true);
                    });
                    presetSelect.addEventListener('change', function () {
                        syncMaterialAvailability(row, true);
                        if (!presetSelect.value) {
                            if (namaInput) {
                                namaInput.value = '';
                            }
                            if (tarifInput) {
                                tarifInput.value = '';
                            }
                            return;
                        }
                        var selected = presetSelect.options[presetSelect.selectedIndex];
                        if (!selected || !selected.getAttribute) {
                            return;
                        }
                        var nama = selected.getAttribute('data-nama');
                        var tarif = selected.getAttribute('data-tarif');
                        if (nama && namaInput) {
                            namaInput.value = nama;
                        }
                        if (tarif && tarifInput) {
                            tarifInput.value = tarif;
                        }
                    });
                }
                var remove = row.querySelector('[data-layanan-remove]');
                if (remove) {
                    remove.addEventListener('click', function () {
                        var idInput = row.querySelector('input[name="layanan_id[]"]');
                        if (idInput && idInput.value) {
                            var ok = confirm('Hapus layanan ini?');
                            if (!ok) {
                                return;
                            }
                        }
                        if (row.nextElementSibling?.hasAttribute('data-service-materials')) {
                            row.nextElementSibling.remove();
                        }
                        row.remove();
                    });
                }
            }

            rowsContainer.querySelectorAll('.layanan-row').forEach(bindRow);

            if (!addButton) {
                console.warn('Tombol tambah layanan tidak ditemukan: #btnAddLayanan');
                return;
            }

            addButton.addEventListener('click', function () {
                var key = 'tmp_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 7);
                var row = document.createElement('tr');
                row.className = 'layanan-row';
                row.setAttribute('data-service-key', key);
                row.setAttribute('data-last-service-id', '');
                row.innerHTML = '' +
                        '<td class="px-3 py-2">' +
                        '  <input type="hidden" name="layanan_id[]" value="">' +
                        '  <input type="hidden" name="layanan_key[]" value="' + key + '">' +
                        '  <select name="layanan_jenis[]" class="w-full rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700">' +
                        '    <option value="">Pilih jenis</option>' +
                        '    <option value="tindakan">Tindakan</option>' +
                        '    <option value="lab">Lab</option>' +
                        '    <option value="imunisasi">Imunisasi</option>' +
                        '  </select>' +
                        '</td>' +
                        '<td class="px-3 py-2">' +
                        '  <div class="space-y-1">' +
                        '    <input type="hidden" name="layanan_nama[]" value="">' +
                        '    <input type="hidden" name="layanan_tarif[]" value="">' +
                        '    <div class="max-w-[320px] truncate">' +
                        '      <select name="layanan_item_id[]" class="w-full truncate rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700" data-layanan-preset>' +
                        '        <option value="">Pilih jenis dulu</option>' +
                        '      </select>' +
                        '    </div>' +
                        '  </div>' +
                        '</td>' +
                        '<td class="px-3 py-2 text-center">' +
                        '  <input type="number" name="layanan_qty[]" min="1" step="1" value="1" class="w-16 rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700 text-center">' +
                        '</td>' +
                        '<td class="px-3 py-2">' +
                        '  <input type="text" name="layanan_catatan[]" class="w-full rounded-md border border-slate-200 bg-white px-2 py-1 text-xs text-slate-700" placeholder="Catatan (opsional)">' +
                        '</td>' +
                        '<td class="px-3 py-2 text-right">' +
                        '  <button type="button" class="rounded-md border border-rose-200 px-2 py-1 text-xs font-semibold text-rose-600 hover:bg-rose-50" data-layanan-remove>Hapus</button>' +
                        '</td>';
                rowsContainer.appendChild(row);
                var materialRow = document.createElement('tr');
                materialRow.className = 'bg-slate-50/70';
                materialRow.setAttribute('data-service-materials', '');
                materialRow.setAttribute('data-service-key', key);
                materialRow.innerHTML = '<td colspan="5" class="px-6 py-3"><div class="rounded-lg border border-slate-200 bg-white p-3" data-material-editor data-material-key="' + key + '" data-material-next-index="0"><input type="hidden" name="layanan_material_group_keys[]" value="' + key + '" data-material-group-key>' +
                    '<p class="text-xs text-slate-500" data-material-hint>Pilih layanan terlebih dahulu.</p>' +
                    '<div data-material-controls class="hidden">' +
                    '<div class="flex items-start justify-between gap-2"><div><p class="text-xs font-semibold uppercase tracking-wide text-slate-600">Bahan/Alat Habis Pakai</p><p class="mt-1 text-xs text-slate-500">Bahan akan disimpan bersama layanan saat RME disimpan.</p></div><button type="button" class="rounded-md border border-slate-200 px-2 py-1 text-xs font-semibold text-slate-700" data-material-add>+ Tambah Bahan</button></div>' +
                    '<div class="mt-3 space-y-2" data-material-rows></div></div></div></td>';
                rowsContainer.appendChild(materialRow);
                bindMaterialEditor(materialRow.querySelector('[data-material-editor]'));
                bindRow(row);
            });

            function bindMaterialEditor(editor) {
                if (!editor) return;
                var key = editor.getAttribute('data-material-key');
                var rows = editor.querySelector('[data-material-rows]');
                var add = editor.querySelector('[data-material-add]');
                if (!rows) return;

                function bindMaterialRow(row) {
                    var select = row.querySelector('[data-material-item]');
                    if (select && !select.disabled) {
                        select.addEventListener('change', function () {
                            if (window.KamariRmeMaterialUi) window.KamariRmeMaterialUi.updateUnit(select);
                        });
                        if (window.KamariRmeMaterialUi) window.KamariRmeMaterialUi.loadItems(select);
                    }
                }

                rows.querySelectorAll('[data-material-row]').forEach(bindMaterialRow);
                rows.addEventListener('click', function (event) {
                    var remove = event.target.closest('[data-material-remove]');
                    if (!remove || !rows.contains(remove)) return;
                    var material = remove.closest('[data-material-row]');
                    if (!material) return;
                    material.remove();
                    if (!rows.querySelector('[data-material-row]')) {
                        rows.innerHTML = '<p class="text-xs text-slate-500" data-material-empty>Belum ada bahan/alat habis pakai.</p>';
                    }
                });
                add?.addEventListener('click', function () {
                    var serviceRow = editor.closest('[data-service-materials]')?.previousElementSibling;
                    var serviceSelect = serviceRow && serviceRow.querySelector('[data-layanan-preset]');
                    if (!serviceSelect || !serviceSelect.value) return;
                    rows.querySelector('[data-material-empty]')?.remove();
                    var index = parseInt(editor.getAttribute('data-material-next-index') || '0', 10);
                    editor.setAttribute('data-material-next-index', String(index + 1));
                    var material = document.createElement('div');
                    material.className = 'grid gap-2 sm:grid-cols-[minmax(0,2fr)_110px_minmax(0,2fr)_auto]';
                    material.setAttribute('data-material-row', '');
                    material.innerHTML = '<select name="layanan_materials[' + key + '][' + index + '][id_item]" data-material-item class="rounded-md border border-slate-200 px-2 py-1.5 text-xs"><option value="">Memuat bahan/barang...</option></select>' +
                        '<input type="number" name="layanan_materials[' + key + '][' + index + '][qty]" min="0.001" step="0.001" data-material-qty placeholder="Jumlah" class="rounded-md border border-slate-200 px-2 py-1.5 text-xs">' +
                        '<span class="inline-flex items-center rounded-md border border-slate-200 bg-slate-50 px-2 py-1.5 text-xs font-semibold uppercase text-slate-600" data-material-unit></span>' +
                        '<input type="text" name="layanan_materials[' + key + '][' + index + '][catatan]" placeholder="Catatan (opsional)" class="rounded-md border border-slate-200 px-2 py-1.5 text-xs">' +
                        '<button type="button" class="rounded-md border border-rose-200 px-2 py-1 text-xs font-semibold text-rose-600" data-material-remove>Hapus</button>';
                    rows.appendChild(material);
                    bindMaterialRow(material);
                });
                var serviceRow = editor.closest('[data-service-materials]')?.previousElementSibling;
                syncMaterialAvailability(serviceRow, false);
            }

            document.querySelectorAll('[data-material-editor]').forEach(bindMaterialEditor);

        })();
    </script>

    <script>
        (function () {
            var draftForm = document.getElementById('rme-draft-form');
            var finalizeForm = document.getElementById('rme-finalize-form');
            if (!draftForm || !finalizeForm) {
                return;
            }
            draftForm.addEventListener('submit', function (event) {
                if (draftForm.dataset.submitting) { event.preventDefault(); return; }
                draftForm.dataset.submitting = '1';
            });
            finalizeForm.addEventListener('submit', function (event) {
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
            }, true);
        })();
    </script>
@endsection
