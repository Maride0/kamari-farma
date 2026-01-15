<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Laporan Penjualan</h2>
                <p class="text-xs text-slate-500">Ringkasan penjualan sesuai alur Bab 3.</p>
            </div>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" action="{{ route('kasir.laporan.penjualan') }}" class="flex flex-wrap items-end gap-3">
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
                    <a
                        href="{{ route('kasir.laporan.penjualan') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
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
                                <th class="px-4 py-3 text-right font-semibold">Jumlah Bruto</th>
                                <th class="px-4 py-3 text-right font-semibold">PPN</th>
                                <th class="px-4 py-3 text-right font-semibold">Jumlah Neto</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-700">
                            @forelse ($transactions as $trx)
                                <tr>
                                    <td class="px-4 py-3">{{ \Carbon\Carbon::parse($trx->tgl_transaksi)->format('d/m/Y') }}</td>
                                    <td class="px-4 py-3 font-semibold">{{ $trx->no_transaksi }}</td>
                                    <td class="px-4 py-3">{{ $trx->jenis_transaksi }}</td>
                                    <td class="px-4 py-3 uppercase text-xs font-semibold">{{ $trx->metode }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->jumlah_bruto, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->ppn, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right font-semibold">{{ number_format($trx->jumlah_neto, 0, ',', '.') }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-4 py-8 text-center text-slate-500">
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
</x-app-layout>
