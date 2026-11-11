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
                            placeholder="Nama dokter"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Tahun</label>
                        <input type="number" name="year" min="2000" max="2100" value="{{ $filters['year'] }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Bulan</label>
                        <select name="month" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none">
                            @foreach (range(1, 12) as $month)
                                <option value="{{ $month }}" @selected($month === $filters['month'])>{{ str_pad((string) $month, 2, '0', STR_PAD_LEFT) }}</option>
                            @endforeach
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
                                <th class="px-4 py-3 text-right font-semibold">Honor Timbul</th>
                                <th class="px-4 py-3 text-right font-semibold">Honor Dibayar</th>
                                <th class="px-4 py-3 text-right font-semibold">Sisa Utang Honor</th>
                                <th class="px-4 py-3 text-center font-semibold">Status</th>
                                <th class="px-4 py-3 text-right font-semibold">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-slate-700">
                            @forelse ($transactions as $trx)
                                <tr>
                                    <td class="px-4 py-3 font-semibold">
                                        @if ($trx->sisa_honor > 0)
                                            <button type="button" data-open-honor-details
                                                data-dokter-id="{{ $trx->dokter_id }}"
                                                data-reconciliation-id="honor-card-{{ $loop->index }}"
                                                data-dokter-name="{{ $trx->dokter?->user?->name ?? '-' }}"
                                                aria-haspopup="dialog" aria-controls="honor-detail-modal"
                                                class="rounded text-left text-blue-700 underline decoration-blue-300 underline-offset-4 hover:text-blue-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-blue-600">{{ $trx->dokter?->user?->name ?? '-' }}</button>
                                        @else
                                            {{ $trx->dokter?->user?->name ?? '-' }}
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">Rp {{ number_format($trx->honor_timbul, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">Rp {{ number_format($trx->honor_dibayar, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right">Rp {{ number_format($trx->sisa_honor, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-center">
                                        <span class="{{ $trx->status_honor === 'Sudah Dibayar' ? 'text-emerald-600' : 'text-amber-600' }} font-semibold">
                                            {{ $trx->status_honor }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        @if ($trx->sisa_honor <= 0)
                                            <button
                                                type="button"
                                                data-open-honor-details
                                                data-dokter-id="{{ $trx->dokter_id }}"
                                                data-reconciliation-id="honor-card-{{ $loop->index }}"
                                                data-can-pay="{{ $trx->sisa_honor > 0 && ! $trx->settlement_blocked ? 'true' : 'false' }}"
                                                data-dokter-name="{{ $trx->dokter?->user?->name ?? '-' }}"
                                                aria-haspopup="dialog" aria-controls="honor-detail-modal"
                                                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400"
                                            >
                                                Lihat Rincian
                                            </button>
                                        @else
                                            <button type="button" data-open-settlement
                                                data-dokter-id="{{ $trx->dokter_id }}"
                                                data-reconciliation-id="honor-card-{{ $loop->index }}"
                                                data-can-pay="{{ $trx->settlement_blocked ? 'false' : 'true' }}"
                                                data-dokter-name="{{ $trx->dokter?->user?->name ?? '-' }}"
                                                @disabled($trx->settlement_blocked)
                                                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400">Bayar Honor Bulan Ini</button>
                                        @endif
                                        <template id="honor-card-{{ $loop->index }}">
                                            @include('admin.laporan.partials.doctor-honor-reconciliation', ['card' => $reconciliations[$trx->dokter_id]])
                                        </template>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-slate-500">
                                        Tidak ada honor dokter yang timbul pada periode ini.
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

<div id="honor-detail-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-3 sm:px-4" role="dialog" aria-modal="true" aria-labelledby="honor-detail-title">
    <div class="max-h-[90vh] w-full max-w-6xl overflow-y-auto rounded-xl bg-white p-4 shadow-xl sm:p-5">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h2 id="honor-detail-title" class="text-sm font-semibold text-slate-800">Rincian Honor Dokter</h2>
                <p class="mt-1 text-xs text-slate-500"><span data-honor-detail-doctor></span> · {{ $filters['year'] }}-{{ str_pad((string) $filters['month'], 2, '0', STR_PAD_LEFT) }}</p>
            </div>
            <button type="button" data-close-honor-details class="shrink-0 rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50">Tutup</button>
        </div>
        <div class="mt-4 text-left" data-honor-detail-content></div>
    </div>
</div>

<div
    id="fee-settlement-modal"
    data-period-year="{{ $filters['year'] }}"
    data-period-month="{{ $filters['month'] }}"
    class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4"
    role="dialog"
    aria-modal="true"
>
    <div class="max-h-[90vh] w-full max-w-6xl overflow-y-auto rounded-xl bg-white p-5 shadow-xl">
        <div class="text-sm font-semibold text-slate-800">Pembayaran Honor Dokter</div>
        <div class="mt-1 text-xs text-slate-500">Menampilkan rincian transaksi yang menjadi dasar perhitungan honor dokter pada periode yang dipilih.</div>
        <form method="POST" action="{{ route('admin.laporan.jasa-dokter.cairkan') }}" class="mt-4 space-y-3">
            @csrf
            <input type="hidden" name="doctor_id" value="" />
            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                <div><span class="font-semibold text-slate-700">Dokter:</span> <span data-settlement-doctor>-</span></div>
                <div class="mt-1"><span class="font-semibold text-slate-700">Periode:</span> <span data-settlement-period>-</span></div>
            </div>
            <input type="hidden" name="year" value="{{ $filters['year'] }}" />
            <input type="hidden" name="month" value="{{ $filters['month'] }}" />
            <div data-reconciliation-content></div>
            <div data-settlement-controls class="hidden space-y-3">
                <div>
                    <label class="text-xs font-semibold text-slate-700">Sumber pembayaran</label>
                    <select name="source" required class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700">
                        <option value="cash">Kas</option>
                        <option value="bank">Bank</option>
                    </select>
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
                    data-pay-honor
                    disabled
                    class="hidden rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                >
                    Bayar Honor Bulan Ini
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
                <label class="text-xs font-semibold text-slate-700">Tahun</label>
                <input type="number" name="year" min="2000" max="2100" value="{{ $filters['year'] }}" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700" />
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-700">Bulan</label>
                <select name="month" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700">
                    @foreach (range(1, 12) as $month)
                        <option value="{{ $month }}" @selected($month === $filters['month'])>{{ str_pad((string) $month, 2, '0', STR_PAD_LEFT) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="text-xs font-semibold text-slate-700">Cari</label>
                <input
                    type="text"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="Nama dokter"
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
        const detailModal = document.getElementById('honor-detail-modal');
        let detailTrigger = null;
        const closeDetailModal = () => {
            detailModal?.classList.add('hidden');
            detailModal?.classList.remove('flex');
            detailTrigger?.focus();
        };
        document.querySelectorAll('[data-open-honor-details]').forEach((button) => {
            button.addEventListener('click', () => {
                const template = document.getElementById(button.dataset.reconciliationId);
                if (!detailModal || !template) return;
                detailTrigger = button;
                detailModal.querySelector('[data-honor-detail-doctor]').textContent = button.dataset.dokterName ?? '-';
                detailModal.querySelector('[data-honor-detail-content]').replaceChildren(template.content.cloneNode(true));
                detailModal.classList.remove('hidden');
                detailModal.classList.add('flex');
                detailModal.querySelector('[data-close-honor-details]').focus();
            });
        });
        detailModal?.querySelector('[data-close-honor-details]')?.addEventListener('click', closeDetailModal);
        detailModal?.addEventListener('click', (event) => {
            if (event.target === detailModal) closeDetailModal();
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && detailModal && !detailModal.classList.contains('hidden')) closeDetailModal();
        });

        const settlementModal = document.getElementById('fee-settlement-modal');
        const settlementButtons = document.querySelectorAll('[data-open-settlement]');
        const closeSettlementButton = settlementModal?.querySelector('[data-close-settlement]');
        const doctorField = settlementModal?.querySelector('[data-settlement-doctor]');
        const periodField = settlementModal?.querySelector('[data-settlement-period]');
        const doctorIdInput = settlementModal?.querySelector('input[name="doctor_id"]');
        const formatPeriod = () => {
            return `${settlementModal?.dataset.periodYear ?? ''}-${String(settlementModal?.dataset.periodMonth ?? '').padStart(2, '0')}`;
        };

        const openSettlementModal = (button) => {
            if (!settlementModal) return;
            const doctorName = button.dataset.dokterName ?? '-';
            const doctorId = button.dataset.dokterId ?? '';

            doctorField.textContent = doctorName;
            periodField.textContent = formatPeriod();
            const template = document.getElementById(button.dataset.reconciliationId);
            if (!template) return;
            settlementModal.querySelector('[data-reconciliation-content]').replaceChildren(template.content.cloneNode(true));
            const canPay = button.dataset.canPay === 'true';
            settlementModal.querySelector('[data-settlement-controls]').classList.toggle('hidden', !canPay);
            const payButton = settlementModal.querySelector('[data-pay-honor]');
            payButton.disabled = !canPay;
            payButton.classList.toggle('hidden', !canPay);
            settlementModal.querySelector('select[name="source"]').disabled = !canPay;
            settlementModal.querySelector('input[name="catatan"]').disabled = !canPay;
            doctorIdInput.value = doctorId;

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
