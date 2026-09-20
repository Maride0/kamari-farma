<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Laporan Penjualan</h2>
                <p class="text-xs text-slate-500">Ringkasan penjualan berdasarkan pembayaran yang berhasil.</p>
            </div>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" action="{{ route('admin.laporan.penjualan') }}" class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[200px] flex-1">
                        <label class="text-sm font-semibold text-slate-700">Cari</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $filters['q'] ?? '' }}"
                            placeholder="No transaksi"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Dari</label>
                        <input
                            type="date"
                            name="from"
                            value="{{ $filters['from'] ?? '' }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Sampai</label>
                        <input
                            type="date"
                            name="to"
                            value="{{ $filters['to'] ?? '' }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Metode</label>
                        <select
                            name="method"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Semua</option>
                            <option value="cash" @selected(($filters['method'] ?? '') === 'cash')>Cash</option>
                            <option value="qris" @selected(($filters['method'] ?? '') === 'qris')>QRIS</option>
                        </select>
                    </div>
                    <button
                        type="submit"
                        class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        Terapkan
                    </button>
                    <button
                        type="button"
                        data-open-cetak
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Cetak Laporan
                    </button>
                    <a
                        href="{{ route('admin.laporan.penjualan') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="text-sm font-semibold text-slate-800">{{ $dailyLabel ?? 'Total Penjualan Hari Ini' }}</div>
                    <div class="mt-3 grid gap-2 text-sm text-slate-600">
                        <div class="flex items-center justify-between">
                            <span>Subtotal</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($dailyTotals['subtotal'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Diskon</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($dailyTotals['diskon'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Total</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($dailyTotals['total'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="text-sm font-semibold text-slate-800">{{ $monthLabel ?? 'Total Penjualan Bulan Ini' }}</div>
                    <div class="mt-3 grid gap-2 text-sm text-slate-600">
                        <div class="flex items-center justify-between">
                            <span>Subtotal</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($monthTotals['subtotal'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Diskon</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($monthTotals['diskon'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Total</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($monthTotals['total'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50 text-slate-600">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold">Tanggal</th>
                                <th class="px-4 py-3 text-left font-semibold">No Transaksi</th>
                                <th class="px-4 py-3 text-left font-semibold">Jenis Transaksi</th>
                                <th class="px-4 py-3 text-left font-semibold">Metode Pembayaran</th>
                                <th class="px-4 py-3 text-right font-semibold">Subtotal</th>
                                <th class="px-4 py-3 text-right font-semibold">Diskon</th>
                                <th class="px-4 py-3 text-right font-semibold">Total</th>
                                <th class="px-4 py-3 text-left font-semibold">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-700">
                            @forelse ($transactions as $trx)
                                <tr>
                                    <td class="px-4 py-3">{{ \Carbon\Carbon::parse($trx->report_payment_at ?? $trx->tgl_transaksi)->format('d/m/Y') }}</td>
                                    <td class="px-4 py-3 font-semibold">{{ $trx->no_transaksi }}</td>
                                    <td class="px-4 py-3">{{ $trx->jenis_transaksi }}</td>
                                    <td class="px-4 py-3 uppercase text-xs font-semibold">{{ $trx->metode }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->jumlah_bruto, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->diskon_laporan, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right font-semibold">{{ number_format($trx->jumlah_neto, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3">
                                        @if ($trx->qrisPayoutEligible && $trx->payoutPaymentId)
                                            <form method="POST" action="{{ route('admin.pembayaran.settle-bank', $trx->payoutPaymentId) }}" onsubmit="return confirm('Tandai dana QRIS ini sudah masuk ke rekening bank?');">
                                                @csrf
                                                <button
                                                    type="submit"
                                                    class="inline-flex items-center rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                                                >
                                                    Tandai Dana Masuk Bank
                                                </button>
                                            </form>
                                        @elseif ($trx->qrisPayoutSettled)
                                            <span class="text-xs font-semibold text-emerald-600">Sudah masuk bank</span>
                                        @else
                                            <span class="text-xs text-slate-400">-</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                        <td colspan="8" class="px-4 py-8 text-center text-slate-500">
                                        Tidak ada data penjualan pada periode ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-slate-200 px-4 py-3">
                    {{ $transactions->links() }}
                </div>
            </div>
        </div>
    </div>
</x-admin-layout>

<div id="cetak-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true">
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
        <div class="text-sm font-semibold text-slate-800">Cetak Laporan Penjualan</div>
        <div class="mt-1 text-xs text-slate-500">Pilih periode laporan untuk PDF.</div>
        <form method="GET" action="{{ route('admin.laporan.penjualan.cetak') }}" target="_blank" class="mt-4 space-y-3">
            <div>
                <label class="text-xs font-semibold text-slate-700">Dari</label>
                <input
                    type="date"
                    name="from"
                    value="{{ $filters['from'] ?? '' }}"
                    class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700"
                />
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-700">Sampai</label>
                <input
                    type="date"
                    name="to"
                    value="{{ $filters['to'] ?? '' }}"
                    class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700"
                />
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-700">Metode</label>
                <select
                    name="method"
                    class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700"
                >
                    <option value="">Semua</option>
                    <option value="cash" @selected(($filters['method'] ?? '') === 'cash')>Tunai</option>
                    <option value="qris" @selected(($filters['method'] ?? '') === 'qris')>QRIS</option>
                </select>
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-700">Cari</label>
                <input
                    type="text"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="No transaksi"
                    class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700"
                />
            </div>
            <div class="mt-4 flex items-center justify-end gap-2">
                <button
                    type="button"
                    data-close-cetak
                    class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50"
                >
                    Batal
                </button>
                <button
                    type="submit"
                    class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                >
                    Cetak PDF
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    (function () {
        const modal = document.getElementById('cetak-modal');
        const openButton = document.querySelector('[data-open-cetak]');
        const closeButton = document.querySelector('[data-close-cetak]');

        const openModal = () => {
            if (!modal) return;
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        };

        const closeModal = () => {
            if (!modal) return;
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        };

        openButton?.addEventListener('click', openModal);
        closeButton?.addEventListener('click', closeModal);
        modal?.addEventListener('click', (event) => {
            if (event.target === modal) {
                closeModal();
            }
        });
    })();
</script>
