<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Laporan Pendapatan</h2>
                <p class="text-xs text-slate-500">Pendapatan apotek dan rincian transaksi berdasarkan pembayaran yang berhasil.</p>
            </div>
        </div>
    </x-slot>

    <style>
        .revenue-transactions { width: 100%; min-width: 1150px; table-layout: fixed; }
        .revenue-transactions th,
        .revenue-transactions td { padding: 10px 12px; vertical-align: top; line-height: 20px; }
        .revenue-transactions th { font-size: 14px; font-weight: 600; white-space: nowrap; }
        .revenue-transactions td { white-space: nowrap; }
        .revenue-transactions .transaction-components {
            white-space: normal;
            overflow-wrap: normal;
            word-break: normal;
            text-align: left;
        }
        .revenue-transactions .settlement-action {
            white-space: nowrap;
            padding: 6px 10px;
            font-size: 12px;
            line-height: 16px;
        }
    </style>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            @if (isset($errors) && $errors->any())
                <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                    @foreach ($errors->all() as $error)
                        <p>{{ $error }}</p>
                    @endforeach
                </div>
            @endif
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

            <p class="text-sm text-slate-600">Periode: {{ $periodLabel ?? 'Semua Periode' }} · Metode: {{ strtoupper($filters['method'] ?? '') ?: 'SEMUA' }} · Pencarian: {{ filled($filters['q'] ?? null) ? $filters['q'] : 'Semua transaksi' }}.</p>
            @isset($accounting)
                @include('shared.reports.revenue-accounting-summary')
            @endisset
            <h2 class="text-sm font-semibold text-slate-800">Ringkasan Transaksi</h2>
            <p class="text-sm text-slate-600">Ringkasan transaksi obat dan layanan berdasarkan pembayaran yang berhasil.</p>

            <div class="grid gap-4 lg:grid-cols-2">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="text-sm font-semibold text-slate-800">{{ $dailyLabel ?? 'Total Transaksi Terbayar — Tanggal tidak tersedia' }}</div>
                    <div class="mt-3 grid gap-2 text-sm text-slate-600">
                        <div class="flex items-center justify-between">
                            <span>Subtotal sebelum diskon</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($dailyTotals['subtotal'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Diskon transaksi</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($dailyTotals['diskon'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Total tagihan setelah diskon</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($dailyTotals['total'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="text-sm font-semibold text-slate-800">{{ $monthLabel ?? 'Total Transaksi Terbayar — Periode tidak tersedia' }}</div>
                    <div class="mt-3 grid gap-2 text-sm text-slate-600">
                        <div class="flex items-center justify-between">
                            <span>Subtotal sebelum diskon</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($monthTotals['subtotal'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Diskon transaksi</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($monthTotals['diskon'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>Total tagihan setelah diskon</span>
                            <span class="font-semibold text-slate-900">Rp {{ number_format($monthTotals['total'] ?? 0, 0, ',', '.') }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="revenue-transactions min-w-full divide-y divide-slate-200 text-sm">
                        <colgroup>
                            <col style="width: 9%;">
                            <col style="width: 10%;">
                            <col style="width: 30%;">
                            <col style="width: 6%;">
                            <col style="width: 10%;">
                            <col style="width: 8%;">
                            <col style="width: 11%;">
                            <col style="width: 16%;">
                        </colgroup>
                        <thead class="bg-slate-50 text-slate-600">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold" title="Tanggal pembayaran pelanggan">Tanggal</th>
                                <th class="px-4 py-3 text-left font-semibold">No. Transaksi</th>
                                <th class="transaction-components px-4 py-3 text-left font-semibold">Jenis Transaksi</th>
                                <th class="px-4 py-3 text-left font-semibold">Metode</th>
                                <th class="px-4 py-3 text-right font-semibold" title="Subtotal sebelum diskon transaksi">Subtotal</th>
                                <th class="px-4 py-3 text-right font-semibold">Diskon</th>
                                <th class="px-4 py-3 text-right font-semibold" title="Total tagihan setelah diskon transaksi">Total Tagihan</th>
                                <th class="px-4 py-3 text-left font-semibold">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-700">
                            @forelse ($transactions as $trx)
                                <tr>
                                    <td class="px-4 py-3">{{ \Carbon\Carbon::parse($trx->report_payment_at ?? $trx->tgl_transaksi)->format('d/m/Y') }}</td>
                                    <td class="px-4 py-3 font-semibold">{{ $trx->no_transaksi }}</td>
                                    <td class="transaction-components px-4 py-3">{{ $trx->jenis_transaksi }}</td>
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
                                                    class="settlement-action inline-flex items-center rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                                                >
                                                    Konfirmasi Dana Masuk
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
                                        Tidak ada data pendapatan pada periode ini.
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
        <div class="text-sm font-semibold text-slate-800">Cetak Laporan Pendapatan</div>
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
