<x-admin-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Dashboard</h2>
            <p class="text-xs text-slate-500">Ringkasan aktivitas admin.</p>
        </div>
    </x-slot>

    @php
        $saleMaximum = max(array_column($salesTrend, 'amount') ?: [0]);
        $saleScale = $saleMaximum > 0 ? max(2, (int) (ceil($saleMaximum / 2 / 10000) * 2 * 10000)) : 1;
        $saleTicks = $saleMaximum > 0 ? [0, intdiv($saleScale, 2), $saleScale] : [0];
        $saleCoordinates = collect($salesTrend)->map(fn ($point, $index) => [
            'x' => 112 + $index * 104,
            'y' => 178 - ($point['amount'] / $saleScale) * 132,
            'date' => $point['date'],
            'amount' => $point['amount'],
        ]);
        $saleLine = $saleCoordinates->map(fn ($point) => $point['x'].','.$point['y'])->implode(' ');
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

    <div class="mt-6 grid gap-6 lg:grid-cols-5" data-admin-dashboard-analytics>
        <x-ui.card class="min-w-0 lg:col-span-3">
            <h2 id="admin-sales-trend-title" class="text-base font-semibold text-slate-900">Tren Penjualan 7 Hari Terakhir</h2>
            <p class="mt-1 text-xs text-slate-500">Total pembayaran berhasil berdasarkan tanggal pembayaran</p>
            <svg class="mt-4 h-auto w-full text-blue-700" viewBox="0 0 800 220" role="img" aria-labelledby="admin-sales-trend-title admin-sales-trend-description" data-sales-trend-chart>
                <desc id="admin-sales-trend-description">Nilai penjualan harian selama tujuh hari terakhir. Nilai lengkap tersedia pada label titik grafik.</desc>
                @foreach ($saleTicks as $tick)
                    @php $tickY = 178 - ($tick / $saleScale) * 132; @endphp
                    <line x1="105" y1="{{ $tickY }}" x2="770" y2="{{ $tickY }}" class="stroke-slate-200" stroke-width="1" />
                    <text x="98" y="{{ $tickY + 4 }}" text-anchor="end" class="fill-slate-500" font-size="11">Rp {{ number_format($tick, 0, ',', '.') }}</text>
                @endforeach
                <polyline points="{{ $saleLine }}" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                @foreach ($saleCoordinates as $point)
                    @php $pointDate = \Carbon\CarbonImmutable::parse($point['date'])->locale('id'); @endphp
                    <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="5" class="fill-blue-700">
                        <title>{{ $pointDate->isoFormat('dddd, D MMMM') }}: Rp {{ number_format($point['amount'], 0, ',', '.') }}</title>
                    </circle>
                    <text x="{{ $point['x'] }}" y="202" text-anchor="middle" class="fill-slate-500" font-size="11">{{ $pointDate->format('d/m') }}</text>
                @endforeach
            </svg>
            <div class="sr-only" data-sales-trend-values>
                @foreach ($salesTrend as $point)
                    <span>{{ $point['date'] }}: Rp {{ number_format($point['amount'], 0, ',', '.') }}</span>
                @endforeach
            </div>
        </x-ui.card>

        <x-ui.card class="min-w-0 lg:col-span-2">
            <h2 class="text-base font-semibold text-slate-900">Konsultasi per Dokter Bulan Ini</h2>
            <p class="mt-1 text-xs text-slate-500">Jumlah RME final menurut tanggal kunjungan</p>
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
    </div>
</x-admin-layout>
