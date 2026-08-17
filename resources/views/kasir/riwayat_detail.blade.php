<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Detail Transaksi</h2>
                <p class="text-xs text-slate-500">Ringkasan transaksi dan item.</p>
            </div>
            <a
                href="{{ route('kasir.riwayat.index', request()->query()) }}"
                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
            >
                Kembali
            </a>
        </div>
    </x-slot>

    @php
        $status = $latestPayment?->status_pembayaran;
        $badgeLabel = 'Draft';
        $badgeClass = 'bg-slate-100 text-slate-600';
        if ($status && in_array($status, $settledStatuses ?? [], true)) {
            $badgeLabel = 'Lunas';
            $badgeClass = 'bg-emerald-100 text-emerald-700';
        } elseif ($status && in_array($status, $inProgressStatuses ?? [], true)) {
            $badgeLabel = 'Proses';
            $badgeClass = 'bg-amber-100 text-amber-700';
        } elseif ($status && in_array($status, $failedStatuses ?? [], true)) {
            $badgeLabel = 'Gagal';
            $badgeClass = 'bg-rose-100 text-rose-700';
        }
        $method = $latestPayment?->metode_pembayaran;
        $methodLabel = $method === 'qris' ? 'QRIS' : ($method === 'cash' ? 'Cash' : '-');
        $invoiceNumber = $trx->invoiceNumber();
        $displayNumber = $invoiceNumber ?: ($trx->no_transaksi ?? $trx->id_transaksi);
        $doctorName = $trx->dokter?->user?->name ?? $trx->dokter?->nama_dokter
            ?? $trx->rme?->dokter?->user?->name ?? $trx->rme?->dokter?->nama_dokter ?? '-';
        $customerName = $trx->pasien?->nama_pasien ?? $trx->pasien?->no_rm ?? $trx->pasien?->id_pasien ?? '-';
        $customerPhone = $trx->pasien?->no_telp ?? '-';
    @endphp

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div class="text-xs text-slate-500">No Transaksi</div>
                        <div class="mt-1 text-lg font-semibold text-slate-800">{{ $displayNumber }}</div>
                        <div class="mt-1 text-xs text-slate-500">Waktu: {{ optional($trx->created_at)->format('d-m-Y H:i') }}</div>
                    </div>
                    <div class="flex flex-col items-end gap-2">
                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold {{ $badgeClass }}">
                            {{ $badgeLabel }}
                        </span>
                        <div class="text-xs text-slate-500">Metode: {{ $methodLabel }}</div>
                        <div class="text-xs text-slate-500">Status: {{ $status ? strtoupper($status) : '-' }}</div>
                    </div>
                </div>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h3 class="text-sm font-semibold text-slate-800">Ringkasan</h3>
                    <div class="mt-4 space-y-2 text-sm text-slate-600">
                        <div class="flex items-center justify-between">
                            <span>Subtotal</span>
                            <span class="font-semibold text-slate-800">Rp {{ number_format($subtotal, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Diskon</span>
                            <span class="font-semibold text-slate-800">
                                {{ number_format($discountPercent, 2, ',', '.') }}% (Rp {{ number_format($discountAmount, 0, ',', '.') }})
                            </span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>PPN</span>
                            <span class="font-semibold text-slate-800">Rp {{ number_format($ppn ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between text-base font-semibold text-slate-900">
                            <span>Total Tagihan</span>
                            <span>Rp {{ number_format($totalTagihan, 0, ',', '.') }}</span>
                        </div>
                    </div>
                </div>

                <div class="space-y-4">
                    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                        <h3 class="text-sm font-semibold text-slate-800">Customer</h3>
                        <div class="mt-3 text-sm text-slate-600">
                            <div class="font-semibold text-slate-800">{{ $customerName }}</div>
                            <div class="text-xs text-slate-500">Telepon: {{ $customerPhone }}</div>
                        </div>
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                        <h3 class="text-sm font-semibold text-slate-800">Dokter</h3>
                        <div class="mt-3 text-sm text-slate-600">
                            <div class="font-semibold text-slate-800">{{ $doctorName }}</div>
                            <div class="text-xs text-slate-500">Sumber: {{ $trx->id_rme ? 'RME' : '-' }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 px-5 py-4">
                    <h3 class="text-sm font-semibold text-slate-800">Item Transaksi</h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Barang</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Harga @</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Jumlah</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Satuan</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            @forelse ($trx->detailTransaksis as $detail)
                                <tr>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2 text-sm font-semibold text-slate-800">
                                            <span>{{ $detail->nama_item_snapshot ?? $detail->item?->nama_item ?? '-' }}</span>
                                            @if ($detail->source === 'eresep')
                                                <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">
                                                    e-Resep
                                                </span>
                                            @endif
                                        </div>
                                        <div class="text-xs text-slate-500">ID: {{ $detail->id_item ?? '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-sm text-slate-700">Rp {{ number_format((int) ($detail->harga_satuan ?? 0), 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">{{ (int) ($detail->qty ?? 0) }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">{{ $detail->satuan_snapshot ?? '-' }}</td>
                                    <td class="px-4 py-3 text-sm font-semibold text-slate-800">Rp {{ number_format((int) ($detail->subtotal ?? 0), 0, ',', '.') }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-6 text-center text-sm text-slate-500">
                                        Tidak ada item untuk transaksi ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
