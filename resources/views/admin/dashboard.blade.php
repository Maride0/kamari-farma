<x-admin-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Dashboard</h2>
            <p class="text-xs text-slate-500">Ringkasan aktivitas apotek.</p>
        </div>
    </x-slot>

    @php
        $trend = $dashboardRevenue['trend'];
        $minimum = min(0, ...array_column($trend, 'amount'));
        $maximum = max(0, ...array_column($trend, 'amount'));
        $range = max(1, $maximum - $minimum);
        $chartY = fn ($amount) => 152 - (($amount - $minimum) / $range) * 144;
        $coordinates = collect($trend)->map(fn ($point, $index) => $point + ['x' => 8 + $index * 704 / max(1, count($trend) - 1), 'y' => $chartY($point['amount'])]);
        $line = $coordinates->map(fn ($point) => $point['x'].','.$point['y'])->implode(' ');
        $ticks = array_unique([$minimum, 0, $maximum]);
        $axisWidth = max(array_map(fn ($tick) => strlen('Rp '.number_format($tick, 0, ',', '.')), $ticks)) * 0.4;
        $consultationMaximum = max(1, max(array_column($consultationsByDoctor, 'count') ?: [0]));
    @endphp

    <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
        <x-ui.card>
            <div class="text-sm text-slate-500">Pengguna</div>
            <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $userCount ?? '-' }}</div>
        </x-ui.card>
        <x-ui.card>
            <div class="text-sm text-slate-500">Dokter</div>
            <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $dokterCount ?? '-' }}</div>
        </x-ui.card>
        <x-ui.card>
            <div class="text-sm text-slate-500">Item</div>
            <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $itemCount ?? '-' }}</div>
        </x-ui.card>
    </div>

    @include('admin.partials.registration-trend')

    <div class="mt-6 grid min-w-0 gap-6 lg:grid-cols-5" data-admin-dashboard-analytics data-admin-revenue-analytics>
        <x-ui.card class="min-w-0 lg:col-span-3">
            <h2 id="admin-revenue-trend-title" class="text-base font-semibold text-slate-900">Tren Pendapatan Apotek — 7 Hari Terakhir</h2>
            <div class="mt-3 flex flex-wrap items-baseline justify-between gap-2">
                <span class="text-xs text-slate-500">Total 7 hari terakhir</span>
                <span class="text-xl font-semibold text-slate-900" data-revenue-total>Rp {{ number_format($dashboardRevenue['total'], 0, ',', '.') }}</span>
            </div>
            @if ($dashboardRevenue['incomplete'])
                <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status" data-revenue-coverage-warning>
                    Sebagian pendapatan belum tersedia. <a href="{{ route('admin.laporan.penjualan') }}" class="font-medium underline">Lihat Laporan Pendapatan</a>.
                </p>
            @endif
            <div class="mt-4 flex min-w-0 gap-2">
                <div class="relative h-40 shrink-0 text-right text-[10px] text-slate-500" style="width: {{ $axisWidth }}rem" aria-hidden="true">
                    @foreach ($ticks as $tick)
                        <span class="absolute right-0 whitespace-nowrap" style="top: {{ $chartY($tick) / 160 * 100 }}%; transform: translateY(-50%)">Rp {{ number_format($tick, 0, ',', '.') }}</span>
                    @endforeach
                </div>
                <div class="min-w-0 flex-1">
                    <svg class="h-40 w-full overflow-visible text-blue-700" viewBox="0 0 720 160" preserveAspectRatio="none" role="img" aria-labelledby="admin-revenue-trend-title admin-revenue-trend-description" data-revenue-trend-chart>
                        <desc id="admin-revenue-trend-description">Pendapatan apotek per hari selama tujuh hari terakhir. Nilai lengkap tersedia pada setiap titik.</desc>
                        @foreach ($ticks as $tick)
                            <line x1="0" y1="{{ $chartY($tick) }}" x2="720" y2="{{ $chartY($tick) }}" class="stroke-slate-200" stroke-width="1" vector-effect="non-scaling-stroke" />
                        @endforeach
                        <polyline points="{{ $line }}" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
                        @foreach ($coordinates as $point)
                            @php $pointDate = \Carbon\CarbonImmutable::parse($point['date'], 'Asia/Jakarta')->locale('id'); @endphp
                            <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="4" class="fill-blue-700" tabindex="0" aria-label="{{ $pointDate->isoFormat('dddd, D MMMM') }}: Rp {{ number_format($point['amount'], 0, ',', '.') }}">
                                <title>{{ $pointDate->isoFormat('dddd, D MMMM') }}: Rp {{ number_format($point['amount'], 0, ',', '.') }}</title>
                            </circle>
                        @endforeach
                    </svg>
                    <div class="relative mt-2 h-4 text-[10px] text-slate-500" aria-hidden="true">
                        @foreach ($trend as $point)
                            <span class="absolute whitespace-nowrap {{ $loop->index % 2 === 1 ? 'hidden sm:inline' : '' }}" style="left: {{ $loop->index / max(1, count($trend) - 1) * 100 }}%; transform: translateX({{ $loop->first ? '0' : ($loop->last ? '-100%' : '-50%') }})">{{ \Carbon\CarbonImmutable::parse($point['date'], 'Asia/Jakarta')->format('d/m') }}</span>
                        @endforeach
                    </div>
                </div>
            </div>
        </x-ui.card>
        <div class="min-w-0 lg:col-span-2">
            @include('admin.partials.revenue-analytics', ['revenue' => $dashboardRevenue])
        </div>
    </div>
    <x-ui.card class="mt-6 min-w-0" data-doctor-consultations>
        <h2 class="text-base font-semibold text-slate-900">Konsultasi per Dokter Bulan Ini</h2>
        <p class="mt-1 text-xs text-slate-500">Konsultasi selesai pada bulan berjalan.</p>
        @if ($consultationsByDoctor)
            <ol class="mt-5 space-y-4" aria-label="Konsultasi selesai per dokter" data-doctor-consultation-chart>
                @foreach ($consultationsByDoctor as $doctor)
                    <li>
                        <div class="flex items-center justify-between gap-3">
                            <span class="min-w-0 truncate text-sm font-medium text-slate-700">{{ $doctor['doctor_name'] }}</span>
                            <span class="shrink-0 text-sm font-semibold text-slate-900">{{ $doctor['count'] }} <span class="text-xs font-normal text-slate-500">konsultasi</span></span>
                        </div>
                        <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                            <div class="h-full rounded-full bg-teal-700" style="width: {{ number_format($doctor['count'] / $consultationMaximum * 100, 2, '.', '') }}%"></div>
                        </div>
                    </li>
                @endforeach
            </ol>
        @else
            <p class="mt-6 rounded-lg bg-slate-50 px-4 py-6 text-center text-sm text-slate-500" data-consultations-empty>Belum ada konsultasi selesai bulan ini.</p>
        @endif
    </x-ui.card>
</x-admin-layout>
