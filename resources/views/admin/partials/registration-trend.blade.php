@php
    $points = $registrationTrend['points'];
    $maximum = max(2, ...array_column($points, 'count'));
    $maximum += $maximum % 2;
    $coordinates = collect($points)->map(fn ($point, $index) => $point + [
        'x' => 8 + $index * 704 / max(1, count($points) - 1),
        'y' => 152 - $point['count'] / $maximum * 144,
    ]);
    $line = $coordinates->map(fn ($point) => $point['x'].','.$point['y'])->implode(' ');
    $labelIndexes = array_map(fn ($index) => (int) round($index * (count($points) - 1) / 4), range(0, 4));
@endphp

<x-ui.card class="mt-6 min-w-0" data-registration-trend data-registration-period="{{ $registrationTrend['period'] }}">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="admin-registration-trend-title" class="text-base font-semibold text-slate-900">Tren Pendaftaran Pasien</h2>
            <p class="mt-1 text-xs text-slate-500">{{ $registrationTrend['subtitle'] }} · Berdasarkan waktu pendaftaran</p>
        </div>
        <form method="GET" action="{{ route('admin.dashboard') }}" class="flex max-w-full items-center gap-2" data-registration-period-form>
            <label for="registration-period" class="sr-only">Periode pendaftaran</label>
            <select id="registration-period" name="registration_period" onchange="this.form.requestSubmit()" class="rounded-lg border-slate-300 py-1.5 pl-3 pr-8 text-sm focus:border-blue-500 focus:ring-blue-500">
                @foreach ($registrationTrend['periods'] as $value => $label)
                    <option value="{{ $value }}" @selected($registrationTrend['period'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="rounded-lg bg-slate-100 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-200">Tampilkan</button>
        </form>
    </div>
    <div class="mt-4 flex flex-wrap items-baseline justify-between gap-2">
        <span class="text-xs text-slate-500">Total pendaftaran</span>
        <span class="text-xl font-semibold text-slate-900" data-registration-total>{{ number_format($registrationTrend['total'], 0, ',', '.') }}</span>
    </div>
    <div class="mt-4 flex min-w-0 gap-2">
        <div class="flex h-40 shrink-0 flex-col justify-between py-1 text-right text-xs text-slate-500" aria-hidden="true">
            <span>{{ $maximum }}</span><span>{{ $maximum / 2 }}</span><span>0</span>
        </div>
        <div class="min-w-0 flex-1">
            <svg class="h-40 w-full overflow-visible text-teal-700" viewBox="0 0 720 160" preserveAspectRatio="none" role="img" aria-labelledby="admin-registration-trend-title admin-registration-trend-description" data-registration-trend-chart>
                <desc id="admin-registration-trend-description">Jumlah pendaftaran {{ $registrationTrend['subtitle'] }}. Setiap titik memuat tanggal dan jumlah pendaftaran.</desc>
                @foreach ([8, 80, 152] as $y)
                    <line x1="0" y1="{{ $y }}" x2="720" y2="{{ $y }}" class="stroke-slate-200" vector-effect="non-scaling-stroke" />
                @endforeach
                <polyline points="{{ $line }}" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
                @foreach ($coordinates as $point)
                    <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="4" class="fill-teal-700" tabindex="0" aria-label="{{ $point['tooltip'] }}: {{ $point['count'] }} pendaftaran" data-registration-date="{{ $point['date'] }}" data-registration-count="{{ $point['count'] }}">
                        <title>{{ $point['tooltip'] }}: {{ $point['count'] }} pendaftaran</title>
                    </circle>
                @endforeach
            </svg>
            <div class="relative mt-2 h-4 text-xs text-slate-500" aria-hidden="true">
                @foreach ($labelIndexes as $index)
                    <span class="absolute whitespace-nowrap" style="left: {{ $index / (count($points) - 1) * 100 }}%; transform: translateX({{ $loop->first ? '0' : ($loop->last ? '-100%' : '-50%') }})">{{ $points[$index]['label'] }}</span>
                @endforeach
            </div>
        </div>
    </div>
    @if ($registrationTrend['total'] === 0)
        <p class="mt-3 text-sm text-slate-500" data-registrations-empty>Belum ada pendaftaran pada periode ini.</p>
    @endif
</x-ui.card>
