<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Laporan Honor Dokter</h2>
                <p class="text-xs text-slate-500">Rekap honor/bagi hasil dokter berbasis akrual.</p>
            </div>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" action="{{ route('admin.laporan.jasa-dokter') }}" class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[200px] flex-1">
                        <label class="text-sm font-semibold text-slate-700">Cari</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $filters['q'] ?? '' }}"
                            placeholder="No transaksi atau nama dokter"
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
                    <button
                        type="button"
                        data-open-cetak
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Cetak Laporan
                    </button>
                    <a
                        href="{{ route('admin.laporan.jasa-dokter') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
            </div>

            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 px-4 py-4">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                            <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $dailyLabel }}</div>
                            <div class="mt-1 font-semibold text-slate-900">Rp {{ number_format($dailyTotal ?? 0, 0, ',', '.') }}</div>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                            <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $monthLabel }}</div>
                            <div class="mt-1 font-semibold text-slate-900">Rp {{ number_format($monthTotal ?? 0, 0, ',', '.') }}</div>
                        </div>
                    </div>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50 text-slate-600">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold">Dokter</th>
                                <th class="px-4 py-3 text-center font-semibold">Jumlah Pasien/Transaksi</th>
                                <th class="px-4 py-3 text-right font-semibold">Tarif Konsultasi</th>
                                <th class="px-4 py-3 text-right font-semibold">Total Penerimaan</th>
                                <th class="px-4 py-3 text-right font-semibold">
                                    <span>Persentase Dokter</span>
                                    <span
                                        class="ml-1 inline-flex h-4 w-4 items-center justify-center rounded-full border border-slate-300 text-[10px] font-semibold text-slate-500"
                                        title="Persentase Dokter (Efektif) menunjukkan perbandingan antara Honor Dokter dan Total Penerimaan Pasien pada periode tersebut.&#10;&#10;Rumus:&#10;(Honor Dokter ÷ Total Penerimaan Pasien) × 100%"
                                    >?</span>
                                </th>
                                <th class="px-4 py-3 text-right font-semibold">Fee Dokter</th>
                                <th class="px-4 py-3 text-right font-semibold">Fee Apotek</th>
                                <th class="px-4 py-3 text-right font-semibold">Terbayar</th>
                                <th class="px-4 py-3 text-right font-semibold">Sisa Fee</th>
                                <th class="px-4 py-3 text-center font-semibold">Status Pencairan</th>
                                <th class="px-4 py-3 text-right font-semibold">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-700">
                            @forelse ($transactions as $trx)
                                <tr>
                                    <td class="px-4 py-3 font-semibold">{{ $trx->dokter?->user?->name ?? '-' }}</td>
                                    <td class="px-4 py-3 text-center">{{ $trx->jumlah_transaksi }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->tarif_konsultasi, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->total_jasa, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->persentase_dokter, 2, ',', '.') }}%</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->bagian_dokter, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->bagian_apotek, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->total_terbayar, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($trx->sisa_bayar, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-center">
                                        <span class="{{ $trx->status_pembayaran_jasa === 'Tercairkan' ? 'text-emerald-600' : 'text-amber-600' }} font-semibold">
                                            {{ $trx->status_pembayaran_jasa }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            data-open-settlement
                                            data-dokter-id="{{ $trx->dokter_id }}"
                                            data-dokter-name="{{ $trx->dokter?->user?->name ?? '-' }}"
                                            data-outstanding="{{ $trx->sisa_bayar }}"
                                            class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400"
                                            {{ $trx->sisa_bayar > 0 ? '' : 'disabled' }}
                                        >
                                            Cairkan Fee
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="11" class="px-4 py-8 text-center text-slate-500">
                                        Tidak ada transaksi fee dokter pada periode ini.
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

<div
    id="fee-settlement-modal"
    data-period-from="{{ $filters['from'] ?? '' }}"
    data-period-to="{{ $filters['to'] ?? '' }}"
    class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4"
    role="dialog"
    aria-modal="true"
>
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
        <div class="text-sm font-semibold text-slate-800">Cairkan Fee Dokter</div>
        <div class="mt-1 text-xs text-slate-500">Konfirmasi pencairan fee dokter berbasis akrual.</div>
        <form method="POST" action="{{ route('admin.laporan.jasa-dokter.cairkan') }}" class="mt-4 space-y-3">
            @csrf
            <input type="hidden" name="doctor_id" value="" />
            <input type="hidden" name="from" value="{{ $filters['from'] ?? '' }}" />
            <input type="hidden" name="to" value="{{ $filters['to'] ?? '' }}" />
            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                <div><span class="font-semibold text-slate-700">Dokter:</span> <span data-settlement-doctor>-</span></div>
                <div class="mt-1"><span class="font-semibold text-slate-700">Periode:</span> <span data-settlement-period>-</span></div>
                <div class="mt-1"><span class="font-semibold text-slate-700">Sisa Fee:</span> Rp <span data-settlement-outstanding>0</span></div>
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-700">Jumlah Pencairan</label>
                <input
                    type="number"
                    name="amount"
                    min="1"
                    step="1"
                    required
                    class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700"
                />
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-700">Catatan (opsional)</label>
                <input
                    type="text"
                    name="catatan"
                    maxlength="255"
                    class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700"
                />
            </div>
            <div class="mt-4 flex items-center justify-end gap-2">
                <button
                    type="button"
                    data-close-settlement
                    class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50"
                >
                    Batal
                </button>
                <button
                    type="submit"
                    class="rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                >
                    Proses Pencairan Fee
                </button>
            </div>
        </form>
    </div>
</div>

<div id="cetak-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true">
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
        <div class="text-sm font-semibold text-slate-800">Cetak Laporan Honor Dokter</div>
        <div class="mt-1 text-xs text-slate-500">Pilih periode laporan untuk PDF.</div>
        <form method="GET" action="{{ route('admin.laporan.jasa-dokter.cetak') }}" target="_blank" class="mt-4 space-y-3">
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
                <label class="text-xs font-semibold text-slate-700">Cari</label>
                <input
                    type="text"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="No transaksi atau nama dokter"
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
        const settlementModal = document.getElementById('fee-settlement-modal');
        const settlementButtons = document.querySelectorAll('[data-open-settlement]');
        const closeSettlementButton = settlementModal?.querySelector('[data-close-settlement]');
        const doctorField = settlementModal?.querySelector('[data-settlement-doctor]');
        const periodField = settlementModal?.querySelector('[data-settlement-period]');
        const outstandingField = settlementModal?.querySelector('[data-settlement-outstanding]');
        const amountInput = settlementModal?.querySelector('input[name="amount"]');
        const doctorIdInput = settlementModal?.querySelector('input[name="doctor_id"]');
        const fromInput = settlementModal?.querySelector('input[name="from"]');
        const toInput = settlementModal?.querySelector('input[name="to"]');
        const periodFrom = settlementModal?.dataset.periodFrom ?? '';
        const periodTo = settlementModal?.dataset.periodTo ?? '';

        const formatCurrency = (value) => new Intl.NumberFormat('id-ID').format(value);

        const formatPeriod = () => {
            if (periodFrom && periodTo) {
                return `${periodFrom} - ${periodTo}`;
            }
            if (periodFrom) {
                return `${periodFrom} - Sekarang`;
            }
            if (periodTo) {
                return `Sampai ${periodTo}`;
            }
            return 'Semua Periode';
        };

        const openSettlementModal = (button) => {
            if (!settlementModal) return;
            const outstanding = Number(button.dataset.outstanding ?? 0);
            const doctorName = button.dataset.dokterName ?? '-';
            const doctorId = button.dataset.dokterId ?? '';

            doctorField.textContent = doctorName;
            periodField.textContent = formatPeriod();
            outstandingField.textContent = formatCurrency(outstanding);
            amountInput.value = outstanding > 0 ? String(outstanding) : '';
            amountInput.max = outstanding > 0 ? String(outstanding) : '0';
            doctorIdInput.value = doctorId;
            if (fromInput) {
                fromInput.value = periodFrom;
            }
            if (toInput) {
                toInput.value = periodTo;
            }

            settlementModal.classList.remove('hidden');
            settlementModal.classList.add('flex');
        };

        const closeSettlementModal = () => {
            if (!settlementModal) return;
            settlementModal.classList.add('hidden');
            settlementModal.classList.remove('flex');
        };

        settlementButtons.forEach((button) => {
            button.addEventListener('click', () => openSettlementModal(button));
        });
        closeSettlementButton?.addEventListener('click', closeSettlementModal);
        settlementModal?.addEventListener('click', (event) => {
            if (event.target === settlementModal) {
                closeSettlementModal();
            }
        });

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
