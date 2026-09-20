<x-app-layout title="Dashboard">
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Pembayaran Berhasil Hari Ini</p>
            <p class="mt-2 text-3xl font-bold">Rp {{ number_format($successfulGross, 0, ',', '.') }}</p>
            <p class="mt-1 text-xs text-gray-500">Pembayaran pelanggan berhasil</p>
        </x-ui.card>

        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Transaksi Berhasil</p>
            <p class="mt-2 text-3xl font-bold">{{ number_format($successfulTransactions, 0, ',', '.') }}</p>
            <p class="mt-1 text-xs text-gray-500">Hari ini</p>
        </x-ui.card>

        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Pendaftaran Hari Ini</p>
            <p class="mt-2 text-3xl font-bold">{{ number_format($registrationsToday, 0, ',', '.') }}</p>
            <p class="mt-1 text-xs text-gray-500">Berdasarkan waktu pendaftaran</p>
        </x-ui.card>

        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Menunggu Pembayaran</p>
            <p class="mt-2 text-3xl font-bold">{{ number_format($pendingCount, 0, ',', '.') }}</p>
            <p class="mt-1 text-xs text-gray-500">Perlu perhatian kasir</p>
        </x-ui.card>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <x-ui.card>
            <h3 class="text-sm font-semibold text-gray-900">Metode Pembayaran</h3>
            <div class="mt-4 divide-y divide-gray-100">
                @foreach ($breakdown as $method)
                    <div class="flex items-center justify-between gap-4 py-3 first:pt-0 last:pb-0">
                        <div>
                            <p class="font-medium text-gray-900">{{ $method['label'] }}</p>
                            <p class="mt-1 text-xs text-gray-500">{{ number_format($method['count'], 0, ',', '.') }} transaksi</p>
                        </div>
                        <p class="font-semibold text-gray-900">Rp {{ number_format($method['gross'], 0, ',', '.') }}</p>
                    </div>
                @endforeach
            </div>
        </x-ui.card>

        <x-ui.card>
            <h3 class="text-sm font-semibold text-gray-900">Menunggu Pembayaran</h3>
            @if ($pendingTransactions->isEmpty())
                <p class="mt-4 text-sm text-gray-500">Tidak ada pembayaran yang menunggu.</p>
            @else
                <div class="mt-4 divide-y divide-gray-100">
                    @foreach ($pendingTransactions as $transaction)
                        @php
                            $payment = $transaction->dashboard_payment;
                            $method = match ($payment?->metode_pembayaran) {
                                'cash' => 'Tunai',
                                'qris' => 'QRIS',
                                default => null,
                            };
                            $status = match ($payment?->status_pembayaran) {
                                'pending' => 'Menunggu Pembayaran',
                                'unpaid', null => 'Belum Lunas',
                                default => 'Belum Lunas',
                            };
                            $timestamp = $payment?->created_at ?? $transaction->created_at;
                        @endphp
                        <div class="py-3 first:pt-0 last:pb-0">
                            <div class="flex items-start justify-between gap-4">
                                <div>
                                    <p class="font-medium text-gray-900">{{ $transaction->no_transaksi ?: $transaction->id_transaksi }}</p>
                                    <p class="mt-1 text-sm text-gray-600">{{ $transaction->pasien?->nama_pasien ?? '-' }}</p>
                                </div>
                                <p class="whitespace-nowrap font-semibold text-gray-900">Rp {{ number_format((int) $transaction->total, 0, ',', '.') }}</p>
                            </div>
                            <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-500">
                                @if ($method)<span>{{ $method }}</span>@endif
                                <span>{{ $status }}</span>
                                @if ($timestamp)<span>{{ $timestamp->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d-m-Y H:i') }}</span>@endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>
</x-app-layout>
