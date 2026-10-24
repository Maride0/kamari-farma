<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Buku Besar</h2>
                <p class="text-xs text-slate-500">Mutasi dan saldo akun per periode.</p>
            </div>
            <button type="button" data-open-ledger-print class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">Cetak PDF</button>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            @error('kode_akun') <x-ui.alert type="error">{{ $message }}</x-ui.alert> @enderror
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" action="{{ route('admin.laporan.buku-besar') }}" class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[220px]">
                        <label class="text-sm font-semibold text-slate-700">Akun</label>
                        <select
                            name="kode_akun"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Pilih akun</option>
                            @foreach ($coas as $coa)
                                <option value="{{ $coa->kode_akun }}" @selected(($filters['kode_akun'] ?? '') === $coa->kode_akun)>
                                    {{ $coa->kode_akun }} - {{ $coa->nama_akun }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="min-w-[200px] flex-1">
                        <label class="text-sm font-semibold text-slate-700">Cari</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $filters['q'] ?? '' }}"
                            placeholder="Transaksi, dokter, order/invoice"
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
                    <button
                        type="submit"
                        class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        Terapkan
                    </button>
                    <a
                        href="{{ route('admin.laporan.buku-besar') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
            </div>

            @php
                $normalBalance = $normalBalance ?? 'D';
                $saldoLabel = $normalBalance === 'K' ? 'Saldo (K)' : 'Saldo (D)';
                $accountLabel = $selectedCoa
                    ? $selectedCoa->kode_akun.' - '.$selectedCoa->nama_akun
                    : '-';
            @endphp

            @if (! ($filters['kode_akun'] ?? null))
                <div class="rounded-xl border border-dashed border-slate-200 px-6 py-10 text-center text-sm text-slate-500">
                    Pilih akun untuk melihat buku besar.
                </div>
            @else
                @if ($selectedCoa?->header)
                    <div class="text-xs text-slate-500">
                        Header akun: {{ $selectedCoa->header->name }}
                    </div>
                @endif
                <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200 text-sm">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Tanggal</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Keterangan</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Akun</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Debit</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Kredit</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">{{ $saldoLabel }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 bg-white">
                                @forelse ($entries as $entry)
                                    @php($ledgerReference = $ledgerReferences[$entry->id] ?? [])
                                    <tr>
                                        <td class="px-4 py-3 text-slate-700">{{ optional($entry->tgl_jurnal)->format('d-m-Y') }}</td>
                                        <td class="px-4 py-3 text-slate-700">
                                            <div>{{ $ledgerReference['label'] ?? ($entry->keterangan ?? '-') }}</div>
                                            @if (! empty($ledgerReference['reference']))
                                                <div class="text-xs text-slate-500">{{ $ledgerReference['reference'] }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-slate-700">
                                            <div class="font-semibold text-slate-800">{{ $accountLabel }}</div>
                                        </td>
                                        <td class="px-4 py-3 text-right text-slate-700">
                                            {{ $entry->posisi_dr_cr === 'D' ? number_format($entry->nominal, 0, ',', '.') : '-' }}
                                        </td>
                                        <td class="px-4 py-3 text-right text-slate-700">
                                            {{ $entry->posisi_dr_cr === 'K' ? number_format($entry->nominal, 0, ',', '.') : '-' }}
                                        </td>
                                        <td class="px-4 py-3 text-right font-semibold text-slate-800">
                                            {{ number_format($runningBalances[$entry->id] ?? 0, 0, ',', '.') }}
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-4 py-6 text-center text-sm text-slate-500">
                                            Tidak ada mutasi untuk akun ini.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="border-t border-slate-200 px-4 py-3">
                        {{ $entries->links() }}
                    </div>
                </div>
            @endif
        </div>
    </div>
</x-admin-layout>

<div id="ledger-print-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true" aria-labelledby="ledger-print-title">
    <div class="w-full max-w-lg rounded-xl bg-white p-5 shadow-xl">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h3 id="ledger-print-title" class="text-base font-semibold text-slate-900">Cetak Buku Besar</h3>
                <p class="mt-1 text-xs text-slate-500">Pilih akun dan periode yang akan dicetak.</p>
            </div>
            <button type="button" data-close-ledger-print aria-label="Tutup" class="text-xl leading-none text-slate-400 hover:text-slate-700">&times;</button>
        </div>
        <form method="GET" action="{{ route('admin.laporan.buku-besar.cetak') }}" target="_blank" rel="noopener" class="mt-4 space-y-3">
            <label class="block text-sm font-medium text-slate-700">Akun
                <select name="kode_akun" required class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                    <option value="all" @selected(old('kode_akun', $filters['kode_akun'] ?? 'all') === 'all')>Semua Akun</option>
                    @foreach ($coas as $coa)
                        <option value="{{ $coa->kode_akun }}" @selected(old('kode_akun', $filters['kode_akun'] ?? '') === $coa->kode_akun)>{{ $coa->kode_akun }} — {{ $coa->nama_akun }}</option>
                    @endforeach
                </select>
                <span class="mt-1 block text-xs font-normal text-slate-500">Semua Akun: bagian terpisah untuk akun yang memiliki mutasi sesuai periode dan pencarian, termasuk akun nonaktif.</span>
                @error('kode_akun') <span class="mt-1 block text-xs text-rose-600">{{ $message }}</span> @enderror
            </label>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="text-sm font-medium text-slate-700">Dari
                    <input type="date" name="from" required value="{{ old('from', $filters['from'] ?? now()->startOfMonth()->toDateString()) }}" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                    @error('from') <span class="mt-1 block text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
                <label class="text-sm font-medium text-slate-700">Sampai
                    <input type="date" name="to" required value="{{ old('to', $filters['to'] ?? now()->toDateString()) }}" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                    @error('to') <span class="mt-1 block text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
            </div>
            <input type="hidden" name="q" value="{{ $filters['q'] ?? '' }}">
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-ledger-print class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">Buka PDF</button>
            </div>
        </form>
    </div>
</div>

<script>
    (() => {
        const modal = document.getElementById('ledger-print-modal');
        const open = () => { modal?.classList.remove('hidden'); modal?.classList.add('flex'); };
        const close = () => { modal?.classList.add('hidden'); modal?.classList.remove('flex'); };
        document.querySelector('[data-open-ledger-print]')?.addEventListener('click', open);
        document.querySelectorAll('[data-close-ledger-print]').forEach((button) => button.addEventListener('click', close));
        modal?.addEventListener('click', (event) => { if (event.target === modal) close(); });
        document.addEventListener('keydown', (event) => { if (event.key === 'Escape') close(); });
        @if ($errors->hasAny(['kode_akun', 'from', 'to'])) open(); @endif
    })();
</script>
