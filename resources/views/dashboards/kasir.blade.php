<x-app-layout title="Dashboard Kasir">
    <x-ui.page-header title="Dashboard Kasir" subtitle="Ringkasan operasional hari ini">
        <x-slot name="actions">
            <x-ui.button href="{{ route('kasir.pendaftaran.index') }}" variant="secondary">Pendaftaran</x-ui.button>
            <a href="{{ route('kasir.pos.index') }}" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Buka POS</a>
        </x-slot>
    </x-ui.page-header>
    @php
        $cards = [
            ['key' => 'registrations', 'label' => 'Pendaftaran Hari Ini', 'value' => $registrationsToday, 'badge' => 'Pendaftaran', 'support' => 'Kunjungan aktif hari ini', 'color' => 'bg-blue-50 text-blue-700', 'icon' => 'M8 3h8l4 4v14H4V3h4 M8 11h8 M8 15h5'],
            ['key' => 'waiting', 'label' => 'Menunggu Dipanggil', 'value' => $waitingCount, 'badge' => 'Menunggu', 'support' => 'Pasien hadir dalam antrean', 'color' => 'bg-amber-50 text-amber-800', 'icon' => 'M12 8v4l3 2 M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0'],
            ['key' => 'examining', 'label' => 'Sedang Diperiksa', 'value' => $examiningCount, 'badge' => 'Pemeriksaan', 'support' => 'Termasuk sesi lintas malam', 'color' => 'bg-teal-50 text-teal-700', 'icon' => 'M9 3v6a3 3 0 0 0 6 0V3 M12 12v3a5 5 0 0 0 10 0 M20 12h4'],
            ['key' => 'unpaid', 'label' => 'Menunggu Pembayaran', 'value' => $pendingCount, 'badge' => 'Belum lunas', 'support' => 'Transaksi belum selesai dibayar', 'color' => 'bg-rose-50 text-rose-700', 'icon' => 'M3 5h18v14H3V5 M3 10h18 M7 15h4'],
        ];
    @endphp
    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Ringkasan operasional">
        @foreach ($cards as $card)
            <x-ui.card padding="p-4">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex h-9 w-9 items-center justify-center rounded-lg {{ $card['color'] }}"><svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $card['icon'] }}" /></svg></span>
                    <span class="rounded-full px-2 py-1 text-xs font-semibold {{ $card['color'] }}">{{ $card['badge'] }}</span>
                </div>
                <h2 class="mt-3 text-sm font-medium text-slate-700">{{ $card['label'] }}</h2>
                <p class="mt-1 text-3xl font-semibold text-slate-900" data-kpi="{{ $card['key'] }}">{{ $card['value'] }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $card['support'] }}</p>
            </x-ui.card>
        @endforeach
    </section>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section aria-labelledby="attention-title" data-cashier-attention>
            <x-ui.card>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="attention-title" class="font-semibold text-slate-900">Perlu Tindakan Kasir</h2>
                    <a href="{{ route('kasir.antrean.index') }}" class="text-sm font-semibold text-blue-700 hover:text-blue-800">Lihat Semua Antrean</a>
                </div>
                <div class="mt-3 divide-y divide-slate-100">
                    @forelse ($attentionRows as $registration)
                        <div class="flex flex-wrap items-start justify-between gap-3 py-3" data-attention-registration="{{ $registration->id_registrasi }}">
                            @if (! $registration->isExpiredReservation() && ($queueActions[$registration->id_registrasi]['label'] ?? null) === 'Tandai Hadir')
                                <div class="w-full" data-reservation-checkin-card>
                                    <p class="text-xs font-semibold text-slate-500">Reservasi</p>
                                    @include('kasir.partials.reservation-details', ['reservation' => $registration, 'reservationQueueCode' => $queueCodes->format($registration)])
                                    <p class="mt-3 text-xs text-slate-600">{{ \App\Services\KasirDashboardService::queueStatus($registration) }}</p>
                                </div>
                            @else
                            <div class="min-w-0"><p class="text-sm font-semibold text-slate-800">{{ $queueCodes->format($registration) }} · {{ $registration->pasien?->nama_pasien ?? '-' }}</p><p class="mt-1 text-xs text-slate-500">{{ $registration->dokter?->user?->name ?? $registration->id_dokter }} · {{ $registration->session_start_at->format('d-m-Y H:i') }}–{{ $registration->session_end_at->format('H:i') }}</p><p class="mt-1 text-xs text-slate-600">{{ \App\Services\KasirDashboardService::queueStatus($registration) }}</p></div>
                            @endif
                            @include('dashboards.partials.kasir-queue-action')
                        </div>
                    @empty
                        <p class="py-2 text-sm text-slate-500">Belum ada tindakan kasir yang perlu ditangani.</p>
                    @endforelse
                </div>
                @if ($attentionCount > $attentionRows->count())<p class="mt-3 text-xs text-slate-500">{{ $attentionCount - $attentionRows->count() }} tindakan lainnya · <a href="{{ route('kasir.antrean.index') }}" class="text-blue-700">Lihat Semua Antrean</a></p>@endif
            </x-ui.card>
        </section>

        <div class="space-y-6">
            <section aria-labelledby="ready-title" data-ready-visits>
                <x-ui.card>
                    <h2 id="ready-title" class="font-semibold text-slate-900">Siap Diproses Kasir</h2>
                    <div class="mt-3 divide-y divide-slate-100">
                        @forelse ($readyVisits as $visit)
                            <div class="py-3" data-ready-rme="{{ $visit->id_rme }}">
                                <p class="text-sm font-semibold text-slate-800">{{ $visit->pasien?->nama_pasien ?? '-' }}</p><p class="mt-1 text-xs text-slate-500">{{ $visit->dokter?->user?->name ?? '-' }} · {{ $visit->tgl_kunjungan?->format('d-m-Y') }} · {{ $visit->eResep ? 'Ada e-Resep final' : 'Tanpa e-Resep' }}</p>
                                <form method="POST" action="{{ route('kasir.pos.transaksi.create') }}" class="mt-3">@csrf<input type="hidden" name="id_rme" value="{{ $visit->id_rme }}"><button type="submit" class="rounded-lg bg-blue-700 px-3 py-2 text-xs font-semibold text-white hover:bg-blue-800">Buka POS</button></form>
                            </div>
                        @empty
                            <p class="py-2 text-sm text-slate-500">Belum ada pasien yang siap diproses.</p>
                        @endforelse
                    </div>
                    @if ($readyCount > $readyVisits->count())<p class="mt-3 text-xs text-slate-500">{{ $readyCount - $readyVisits->count() }} kunjungan lainnya · <a href="{{ route('kasir.pos.index') }}" class="text-blue-700">Buka POS</a></p>@endif
                </x-ui.card>
            </section>
            <section aria-labelledby="unpaid-title" data-unpaid-work>
                <x-ui.card>
                    <h2 id="unpaid-title" class="font-semibold text-slate-900">Belum Lunas</h2>
                    <div class="mt-3 divide-y divide-slate-100">
                        @forelse ($pendingTransactions as $transaction)
                            @php $payment = $transaction->dashboard_payment; @endphp
                            <div class="py-3" data-unpaid-transaction="{{ $transaction->id_transaksi }}">
                                <div class="flex flex-wrap justify-between gap-2"><p class="text-sm font-semibold text-slate-800">{{ $transaction->no_transaksi ?: $transaction->id_transaksi }}</p><p class="text-sm font-semibold text-slate-800"><x-rupiah :amount="$transaction->total" /></p></div>
                                <p class="mt-1 text-sm text-slate-700">{{ $transaction->pasien?->nama_pasien ?? '-' }}</p><p class="mt-1 text-xs text-slate-500">{{ $payment?->metode_pembayaran === 'qris' ? 'QRIS' : ($payment ? 'Tunai' : 'Metode belum dipilih') }} · {{ \App\Services\KasirDashboardService::paymentStatus($payment) }}</p>
                                <a href="{{ route('kasir.pos.index', ['trx' => $transaction->id_transaksi]) }}" class="mt-3 inline-flex text-xs font-semibold text-blue-700 hover:text-blue-800">Lanjutkan Transaksi</a>
                            </div>
                        @empty
                            <p class="py-2 text-sm text-slate-500">Belum ada transaksi yang menunggu penyelesaian.</p>
                        @endforelse
                    </div>
                    @if ($pendingCount > $pendingTransactions->count())<p class="mt-3 text-xs text-slate-500">{{ $pendingCount - $pendingTransactions->count() }} transaksi lainnya · <a href="{{ route('kasir.pos.index') }}" class="text-blue-700">Buka POS</a></p>@endif
                </x-ui.card>
            </section>
        </div>
    </div>

    <section class="mt-6" aria-labelledby="payment-summary-title">
        <x-ui.card>
            <h2 id="payment-summary-title" class="font-semibold text-slate-900">Ringkasan Pembayaran Hari Ini</h2>
            <p class="mt-1 text-xs text-slate-500">Pembayaran pelanggan berhasil · nilai bruto sebelum MDR</p>
            <div class="mt-4 grid gap-5 sm:grid-cols-2">
                <div><h3 class="text-xs font-medium text-slate-500">Pembayaran Berhasil Hari Ini</h3><p class="mt-1 text-2xl font-semibold text-slate-900"><x-rupiah :amount="$successfulGross" /></p></div>
                <div><h3 class="text-xs font-medium text-slate-500">Transaksi Berhasil</h3><p class="mt-1 text-2xl font-semibold text-slate-900">{{ $successfulTransactions }}</p></div>
            </div>
            <h3 class="mt-5 text-sm font-semibold text-slate-700">Metode Pembayaran</h3>
            <div class="mt-2 grid gap-3 sm:grid-cols-2">
                @foreach ($breakdown as $method)
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 p-3"><div><p class="text-sm font-medium text-slate-700">{{ $method['label'] }}</p><p class="mt-1 text-xs text-slate-500">{{ $method['count'] }} transaksi</p></div><p class="font-semibold text-slate-800"><x-rupiah :amount="$method['gross']" /></p></div>
                @endforeach
            </div>
        </x-ui.card>
    </section>
</x-app-layout>
