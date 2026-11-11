@extends('dokter.ui.layout')

@section('content')
    <x-ui.page-header title="Dashboard" subtitle="Ringkasan klinis hari ini — {{ $todayLabel }}">
        <x-slot name="actions">
            <x-ui.button tag="a" variant="secondary" href="{{ route('dokter.ui.antrian.index') }}">
                Lihat Antrean
            </x-ui.button>
        </x-slot>
    </x-ui.page-header>

    <div class="mb-6 rounded-xl border border-slate-200 bg-white px-5 py-3 text-sm text-slate-700">
        <span class="font-semibold text-slate-900">Dokter:</span>
        {{ auth()->user()->name ?? '-' }} ({{ auth()->user()->email ?? '-' }})
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-clinical-kpis>
        <x-ui.card padding="p-4">
            <div class="flex items-center justify-between gap-3">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-amber-50 text-amber-800">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3h8l4 4v14H4V3h4 M8 11h8 M8 15h5" /></svg>
                </span>
                <span class="rounded-full px-2 py-1 text-xs font-semibold bg-amber-100 text-amber-800">Antrean</span>
            </div>
            <h2 class="mt-3 text-sm font-medium text-slate-700">Antrean Hari Ini</h2>
            <p class="mt-1 text-3xl font-semibold text-slate-900" data-clinical-metric="queue">{{ $todayQueueCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Pasien hadir dalam sesi praktik aktif</p>
        </x-ui.card>
        <x-ui.card padding="p-4">
            <div class="flex items-center justify-between gap-3">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-blue-50 text-blue-700">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 8v4l3 2 M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0" /></svg>
                </span>
                <span class="rounded-full px-2 py-1 text-xs font-semibold bg-blue-100 text-blue-700">Proses</span>
            </div>
            <h2 class="mt-3 text-sm font-medium text-slate-700">Dalam Pemeriksaan</h2>
            <p class="mt-1 text-3xl font-semibold text-slate-900" data-clinical-metric="progress">{{ $inProgressCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Sedang Anda tangani</p>
        </x-ui.card>
        <x-ui.card padding="p-4">
            <div class="flex items-center justify-between gap-3">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-50 text-emerald-700">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3h8l4 4v14H4V3h4 M8 13l3 3 5-6" /></svg>
                </span>
                <span class="rounded-full px-2 py-1 text-xs font-semibold bg-emerald-100 text-emerald-700">Selesai</span>
            </div>
            <h2 class="mt-3 text-sm font-medium text-slate-700">RME Selesai</h2>
            <p class="mt-1 text-3xl font-semibold text-slate-900" data-clinical-metric="completed">{{ $completedCount }}</p>
            <p class="mt-1 text-xs text-slate-500">RME final hari ini</p>
        </x-ui.card>
        <x-ui.card padding="p-4">
            <div class="flex items-center justify-between gap-3">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-teal-50 text-teal-700">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3h8l4 4v14H4V3h4 M8 13l3 3 5-6" /></svg>
                </span>
                <span class="rounded-full px-2 py-1 text-xs font-semibold bg-teal-100 text-teal-700">Final</span>
            </div>
            <h2 class="mt-3 text-sm font-medium text-slate-700">Final e-Resep</h2>
            <p class="mt-1 text-3xl font-semibold text-slate-900" data-clinical-metric="final">{{ $finalEResepCount }}</p>
            <p class="mt-1 text-xs text-slate-500">e-Resep final hari ini</p>
        </x-ui.card>
    </div>

    <div class="mt-8 grid gap-6 lg:grid-cols-3">
        <x-ui.card class="p-0 lg:col-span-2">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <div><p class="text-sm font-semibold text-slate-900">Daftar Antrean</p><p class="text-xs text-slate-500">Pasien hadir per sesi praktik</p></div>
                <x-ui.button tag="a" variant="ghost" href="{{ route('dokter.ui.antrian.index') }}">Lihat semua</x-ui.button>
            </div>
            <div class="divide-y divide-slate-100" data-doctor-operational-queue>
                @forelse ($queueItems as $registration)
                    <div class="px-5 py-4" data-queue-registration="{{ $registration->id_registrasi }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-semibold text-slate-900">{{ $queueCodes->format($registration) }} · {{ $registration->pasien?->nama_pasien ?? '-' }}</p>
                            <span class="text-xs text-slate-600">{{ \App\Services\DoctorDashboardQueueService::status($registration) }}</span>
                        </div>
                        <div class="mt-1 flex flex-wrap gap-3 text-xs text-slate-500">
                            <span>No. RM: {{ $registration->pasien?->no_rm ?? '-' }}</span>
                            <span>{{ $registration->service_date->format('d-m-Y') }} · Sesi {{ $registration->session_start_at->format('H:i') }}–{{ $registration->session_end_at->format('H:i') }}</span>
                            <span>Jam kunjungan: {{ $registration->rme?->registered_at?->format('H:i') ?? '-' }}</span>
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-10 text-center text-sm text-slate-500">Belum ada pasien hadir dalam antrean.</div>
                @endforelse
            </div>
        </x-ui.card>
        <x-ui.card class="p-5">
            <p class="text-sm font-semibold text-slate-900">Pasien Berikutnya</p>
            @if ($doctorExamining)
                <div class="mt-4" data-current-examination>
                    <p class="text-xs font-semibold text-teal-700">Sedang Diperiksa</p>
                    <p class="mt-2 font-semibold text-slate-900">{{ $currentExamination?->pasien?->nama_pasien ?? $currentRegistration?->pasien?->nama_pasien ?? '-' }}</p>
                    @if ($currentRegistration)<p class="mt-1 text-sm text-slate-600">{{ $queueCodes->format($currentRegistration) }}</p>@endif
                    @if ($currentExamination && app(\App\Services\RmeService::class)->examinationAction($currentExamination, auth()->user()->dokter) === 'continue')
                        <x-ui.button tag="a" class="mt-4" href="{{ route('dokter.ui.rme.show', $currentExamination) }}">Lanjutkan Pemeriksaan</x-ui.button>
                    @endif
                </div>
            @elseif ($nextPatient)
                <div class="mt-4" data-next-registration="{{ $nextPatient->id_registrasi }}">
                    <p class="text-xs text-slate-500">{{ \App\Services\DoctorDashboardQueueService::status($nextPatient) }}</p>
                    <p class="mt-2 font-semibold text-slate-900">{{ $queueCodes->format($nextPatient) }} · {{ $nextPatient->pasien?->nama_pasien ?? '-' }}</p>
                    <p class="mt-1 text-sm text-slate-600">No. RM: {{ $nextPatient->pasien?->no_rm ?? '-' }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $nextPatient->service_date->format('d-m-Y') }} · {{ $nextPatient->session_start_at->format('H:i') }}–{{ $nextPatient->session_end_at->format('H:i') }}</p>
                    @if (app(\App\Services\RmeService::class)->examinationAction($nextPatient->rme->setRelation('visitRegistration', $nextPatient), auth()->user()->dokter) === 'start')
                        <form method="POST" action="{{ route('dokter.ui.rme.claim', $nextPatient->rme) }}" class="mt-4" data-next-examination>
                            @csrf
                            <x-ui.button type="submit" class="w-full">Periksa Pasien</x-ui.button>
                        </form>
                    @endif
                </div>
            @else
                <p class="mt-6 text-sm text-slate-500">Belum ada pasien yang siap diperiksa.</p>
            @endif
            <x-ui.button tag="a" variant="secondary" class="mt-4" href="{{ route('dokter.ui.antrian.index') }}">Lihat Semua Antrean</x-ui.button>
        </x-ui.card>
    </div>

    @php
        $prescriptionCards = [
            ['key' => 'draft', 'label' => 'e-Resep Draft', 'support' => 'Hari Ini', 'badge' => 'Draft', 'color' => 'bg-amber-50 text-amber-800', 'badgeColor' => 'bg-amber-100 text-amber-800', 'icon' => 'M8 3h8l4 4v14H4V3h4 M8 11h8 M8 15h5'],
            ['key' => 'final', 'label' => 'e-Resep Final', 'support' => 'Hari Ini', 'badge' => 'Final', 'color' => 'bg-emerald-50 text-emerald-700', 'badgeColor' => 'bg-emerald-100 text-emerald-700', 'icon' => 'M8 3h8l4 4v14H4V3h4 M8 13l3 3 5-6'],
            ['key' => 'patients_today', 'label' => 'Pasien dengan e-Resep', 'support' => 'Hari Ini', 'badge' => 'Pasien', 'color' => 'bg-blue-50 text-blue-700', 'badgeColor' => 'bg-blue-100 text-blue-700', 'icon' => 'M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M4 21v-2a8 8 0 0 1 16 0v2'],
            ['key' => 'racikan', 'label' => 'e-Resep Racikan', 'support' => 'Hari Ini', 'badge' => 'Racikan', 'color' => 'bg-teal-50 text-teal-700', 'badgeColor' => 'bg-teal-100 text-teal-700', 'icon' => 'M9 3h6 M10 3v7L4 20h16l-6-10V3 M8 15h8'],
        ];
        $periodLabels = ['today' => 'Hari Ini', '7d' => '7 Hari', '30d' => '30 Hari', 'year' => 'Tahun Ini'];
        $weeklyMaximum = max(1, max(array_column($analytics['consultations'], 'count')));
        $weeklyTicks = array_unique([0, intdiv($weeklyMaximum, 2), $weeklyMaximum]);
        $weeklyCoordinates = collect($analytics['consultations'])->map(fn ($point, $index) => [
            'x' => count($analytics['consultations']) === 1 ? 280 : 40 + $index * 480 / (count($analytics['consultations']) - 1),
            'y' => 150 - ($point['count'] / $weeklyMaximum) * 120,
            'count' => $point['count'],
        ]);
        $linePoints = $weeklyCoordinates->map(fn ($point) => $point['x'].','.$point['y'])->implode(' ');
        $diagnosisMaximum = max(1, max(array_column($analytics['diagnoses'], 'count') ?: [0]));
    @endphp

    <section class="mt-8" aria-label="Ringkasan e-Resep" data-prescription-analytics>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($prescriptionCards as $card)
                <x-ui.card padding="p-4">
                    <div class="flex items-center justify-between gap-3">
                        <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg {{ $card['color'] }}">
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $card['icon'] }}" /></svg>
                        </span>
                        <span class="rounded-full px-2 py-1 text-xs font-semibold {{ $card['badgeColor'] }}">{{ $card['badge'] }}</span>
                    </div>
                    <h2 class="mt-3 text-sm font-medium text-slate-700">{{ $card['label'] }}</h2>
                    <p class="mt-1 text-3xl font-semibold text-slate-900" data-prescription-metric="{{ $card['key'] }}">{{ $analytics['prescriptions'][$card['key']] }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $card['support'] }}</p>
                </x-ui.card>
            @endforeach
        </div>
        <p class="mt-2 text-xs text-slate-500">Berdasarkan tanggal dokumen resep. Pasien dihitung satu kali per hari; racikan dihitung per e-Resep.</p>
    </section>

    <section class="mt-8 grid gap-6 lg:grid-cols-2" aria-label="Analitik klinis">
        <x-ui.card class="min-w-0">
            <h2 id="weekly-consultation-heading" class="text-base font-semibold text-slate-900">Tren Konsultasi</h2>
            <form method="GET" action="{{ route('dokter.ui.dashboard') }}" class="mt-2 flex items-center gap-2">
                <input type="hidden" name="diagnosis_period" value="{{ $analytics['diagnosis_period'] }}">
                <label for="consultation-period" class="sr-only">Periode konsultasi</label>
                <select id="consultation-period" name="consultation_period" class="rounded-lg border border-slate-300 px-2 py-1 text-xs">
                    @foreach ($periodLabels as $value => $label)<option value="{{ $value }}" @selected($analytics['consultation_period'] === $value)>{{ $label }}</option>@endforeach
                </select>
                <button type="submit" class="text-xs font-semibold text-blue-700">Terapkan</button>
            </form>
            <p class="mt-1 text-xs text-slate-500">Jumlah RME final berdasarkan tanggal kunjungan</p>
            <svg class="mt-5 h-auto w-full text-blue-700" viewBox="0 0 560 175" role="img" aria-labelledby="weekly-consultation-heading weekly-consultation-description" data-consultation-chart>
                <desc id="weekly-consultation-description">Garis menghubungkan jumlah kunjungan per periode tanpa penghalusan. Tanggal dan nilai lengkap tercantum pada tabel di bawah.</desc>
                @foreach ($weeklyTicks as $tick)
                    @php $tickY = 150 - ($tick / $weeklyMaximum) * 120; @endphp
                    <line x1="40" y1="{{ $tickY }}" x2="520" y2="{{ $tickY }}" class="stroke-slate-200" stroke-width="1" />
                    <text x="30" y="{{ $tickY + 4 }}" text-anchor="end" class="fill-slate-500" font-size="13">{{ $tick }}</text>
                @endforeach
                <polyline points="{{ $linePoints }}" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
                @foreach ($weeklyCoordinates as $point)
                    <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="4" class="fill-blue-700" />
                @endforeach
            </svg>
            <div class="overflow-x-auto"><table class="mt-2 w-full table-fixed text-center text-xs" style="min-width: {{ count($analytics['consultations']) * 64 }}px" data-consultation-values>
                <caption class="sr-only">Jumlah RME final per periode kunjungan</caption>
                <thead><tr>
                    @foreach ($analytics['consultations'] as $point)
                        @php $pointDate = \Carbon\CarbonImmutable::parse($point['date'])->locale('id'); @endphp
                        <th scope="col" class="px-1 py-1 font-medium text-slate-500"><time datetime="{{ $point['date'] }}"><span class="block">{{ $analytics['consultation_period'] === 'year' ? $pointDate->isoFormat('MMM') : $pointDate->isoFormat('ddd') }}</span><span class="block">{{ $analytics['consultation_period'] === 'year' ? $pointDate->format('Y') : $pointDate->format('d/m') }}</span></time></th>
                    @endforeach
                </tr></thead>
                <tbody><tr>
                    @foreach ($analytics['consultations'] as $point)
                        <td class="px-1 py-1 text-sm font-semibold text-slate-900">{{ $point['count'] }}</td>
                    @endforeach
                </tr></tbody>
            </table></div>
            @if ($analytics['final_rme_count'] === 0)
                <p class="mt-4 text-sm text-slate-500">Belum ada konsultasi selesai untuk periode ini.</p>
            @endif
        </x-ui.card>

        <x-ui.card class="min-w-0">
            <h2 class="text-base font-semibold text-slate-900">Ringkasan Diagnosis</h2>
            <form method="GET" action="{{ route('dokter.ui.dashboard') }}" class="mt-2 flex items-center gap-2">
                <input type="hidden" name="consultation_period" value="{{ $analytics['consultation_period'] }}">
                <label for="diagnosis-period" class="sr-only">Periode diagnosis</label>
                <select id="diagnosis-period" name="diagnosis_period" class="rounded-lg border border-slate-300 px-2 py-1 text-xs">
                    @foreach ($periodLabels as $value => $label)<option value="{{ $value }}" @selected($analytics['diagnosis_period'] === $value)>{{ $label }}</option>@endforeach
                </select>
                <button type="submit" class="text-xs font-semibold text-blue-700">Terapkan</button>
            </form>
            <p class="mt-1 text-xs text-slate-500">5 diagnosis terbanyak · {{ $periodLabels[$analytics['diagnosis_period']] }}</p>
            @if ($analytics['diagnoses'])
                <ol class="mt-5 space-y-4" aria-label="Diagnosis menurut jumlah RME final" data-diagnosis-bars>
                    @foreach ($analytics['diagnoses'] as $diagnosis)
                        <li>
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="break-words text-sm font-medium text-slate-700">{{ $diagnosis['name'] }}</p>
                                </div>
                                <span class="shrink-0 text-sm font-semibold text-slate-900">{{ $diagnosis['count'] }} <span class="text-xs font-normal text-slate-500">RME</span></span>
                            </div>
                            <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-slate-100" aria-hidden="true"><div class="h-full rounded-full bg-teal-700" style="width: {{ number_format($diagnosis['count'] / $diagnosisMaximum * 100, 2, '.', '') }}%"></div></div>
                        </li>
                    @endforeach
                </ol>
            @else
                <p class="mt-6 text-sm text-slate-500">Belum ada data diagnosis untuk periode ini.</p>
            @endif
        </x-ui.card>
    </section>

@endsection
