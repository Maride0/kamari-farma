<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Jurnal Umum (Detail)</h2>
                <p class="text-xs text-slate-500">Jurnal umum detail untuk penelusuran.</p>
            </div>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" action="{{ route('admin.laporan.jurnal-umum') }}" class="flex flex-wrap items-end gap-3">
                    <div class="min-w-[200px] flex-1">
                        <label class="text-sm font-semibold text-slate-700">Cari</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $filters['q'] ?? '' }}"
                            placeholder="No transaksi, invoice, order ID"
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
                        <label class="text-sm font-semibold text-slate-700">Akun</label>
                        <select
                            name="kode_akun"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Semua</option>
                            @foreach ($coas as $coa)
                                <option value="{{ $coa->kode_akun }}" @selected(($filters['kode_akun'] ?? '') === $coa->kode_akun)>
                                    {{ $coa->kode_akun }} - {{ $coa->nama_akun }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Jenis</label>
                        <select
                            name="ref_type"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Semua</option>
                            <option value="sales" @selected(($filters['ref_type'] ?? '') === 'sales')>Penjualan</option>
                            <option value="qris_payout" @selected(($filters['ref_type'] ?? '') === 'qris_payout')>Pencairan QRIS ke Bank</option>
                            <option value="doctor_fee_settlement" @selected(($filters['ref_type'] ?? '') === 'doctor_fee_settlement')>Pembayaran Honor Dokter</option>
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
                        Cetak Jurnal Umum
                    </button>
                    <a
                        href="{{ route('admin.laporan.jurnal-umum') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
            </div>

            <div class="space-y-4">
                @forelse ($groups as $group)
                    @php
                        $key = "{$group->ref_type}|{$group->ref_id}";
                        $entries = $entriesByGroup[$key] ?? collect();
                        $reference = $references[$key] ?? [];
                        $totals = $groupTotals[$key] ?? ['debit' => 0, 'credit' => 0, 'balanced' => true];
                        $display = $groupDisplays[$key] ?? [];
                        $mainRef = $display['display_ref'] ?? 'DOC-000000';
                        $typeLabels = [
                            'revenue' => 'Penjualan (Legacy)',
                            'payment' => 'Penjualan',
                            'qris_payout' => 'Pencairan QRIS ke Bank',
                            'doctor_fee_settlement' => 'Pembayaran Honor Dokter',
                            'doctor_fee' => 'Pembayaran Honor Dokter (Legacy)',
                            'adjustment' => 'Penyesuaian',
                        ];
                        $typeBadge = [
                            'revenue' => 'bg-emerald-100 text-emerald-700',
                            'payment' => 'bg-sky-100 text-sky-700',
                        ];
                        $headerBorder = [
                            'revenue' => 'border-emerald-200 bg-emerald-50/40',
                            'payment' => 'border-sky-200 bg-sky-50/40',
                        ];
                        $groupLabel = $typeLabels[$group->ref_type] ?? 'Penyesuaian';
                        $badgeClass = $typeBadge[$group->ref_type] ?? 'bg-slate-100 text-slate-600';
                        $headerClass = $headerBorder[$group->ref_type] ?? 'border-slate-200 bg-white';
                    @endphp
                    <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                        <div class="border-b border-l-4 px-5 py-4 {{ $headerClass }}">
                            <div class="flex flex-wrap items-start justify-between gap-4">
                                <div>
                                    <div class="text-xs text-slate-500">Referensi Utama</div>
                                    <div class="mt-1 text-lg font-semibold text-slate-800">{{ $mainRef }}</div>
                                    @if ($group->ref_type === 'payment' || $group->ref_type === 'qris_payout')
                                        <details class="mt-2 text-xs text-slate-600">
                                            <summary class="cursor-pointer text-slate-500 hover:text-slate-700">Detail</summary>
                                            <div class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2">
                                                <div><span class="text-slate-500">Pasien:</span> {{ $reference['patient_name'] ?? '-' }}{{ !empty($reference['patient_id']) ? ' ('.$reference['patient_id'].')' : '' }}</div>
                                                <div><span class="text-slate-500">Dokter:</span> {{ $reference['doctor_name'] ?? '-' }}{{ !empty($reference['doctor_id']) ? ' ('.$reference['doctor_id'].')' : '' }}</div>
                                                <div><span class="text-slate-500">No. Transaksi:</span> {{ $reference['trx_no'] ?? '-' }}</div>
                                                <div><span class="text-slate-500">Tanggal Transaksi:</span> {{ $reference['transaction_date'] ? \Carbon\Carbon::parse($reference['transaction_date'])->format('d-m-Y') : '-' }}</div>
                                                <div><span class="text-slate-500">Tanggal Pembayaran:</span> {{ $reference['payment_date'] ? \Carbon\Carbon::parse($reference['payment_date'])->format('d-m-Y H:i') : '-' }}</div>
                                                <div><span class="text-slate-500">Metode:</span> {{ $reference['payment_method'] === 'cash' ? 'Tunai' : ($reference['payment_method'] === 'qris' ? 'QRIS' : '-') }}</div>
                                                <div><span class="text-slate-500">Status:</span> {{ in_array($reference['payment_status'] ?? null, ['paid_by_customer', 'settled_to_bank'], true) ? 'Berhasil' : ($reference['payment_status'] ?? '-') }}</div>
                                                @if (!empty($reference['invoice_no']) || !empty($reference['order_id']))
                                                    <div><span class="text-slate-500">Invoice / Order:</span> {{ $reference['invoice_no'] ?? $reference['order_id'] }}</div>
                                                @endif
                                                @if ($group->ref_type === 'payment' && !empty($reference['discount']))
                                                    <div class="sm:col-span-2 mt-2 border-t border-slate-100 pt-2">
                                                        <div><span class="text-slate-500">Diskon Transaksi:</span> {{ rtrim(rtrim(number_format($reference['discount']['percent'], 2, ',', '.'), '0'), ',') }}%</div>
                                                        <div class="mt-1"><span class="text-slate-500">Alokasi Diskon:</span> Obat Rp {{ number_format($reference['discount']['medicine'], 0, ',', '.') }} · Konsultasi Rp {{ number_format($reference['discount']['consultation'], 0, ',', '.') }} · Layanan lain Rp {{ number_format($reference['discount']['other'], 0, ',', '.') }}</div>
                                                    </div>
                                                @endif
                                                @if ($group->ref_type === 'qris_payout')
                                                    <div><span class="text-slate-500">Dana Masuk Bank:</span> {{ \Carbon\Carbon::parse($group->last_date)->format('d-m-Y') }}</div>
                                                    <div><span class="text-slate-500">Sumber:</span> Dana QRIS dalam Settlement → Bank</div>
                                                    <div><span class="text-slate-500">Tujuan:</span> Bank</div>
                                                @endif
                                            </div>
                                        </details>
                                    @elseif ($group->ref_type === 'doctor_fee_settlement')
                                        <details class="mt-2 text-xs text-slate-600">
                                            <summary class="cursor-pointer text-slate-500 hover:text-slate-700">Detail</summary>
                                            <div class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2">
                                                <div><span class="text-slate-500">Dokter:</span> {{ $reference['doctor_name'] ?? '-' }}{{ !empty($reference['doctor_id']) ? ' ('.$reference['doctor_id'].')' : '' }}</div>
                                                <div><span class="text-slate-500">Periode Honor:</span> {{ $reference['honor_period'] ? \Carbon\Carbon::createFromFormat('Y-m', $reference['honor_period'])->format('m/Y') : '-' }}</div>
                                                <div><span class="text-slate-500">Tanggal Pembayaran Honor:</span> {{ \Carbon\Carbon::parse($group->last_date)->format('d-m-Y') }}</div>
                                                <div><span class="text-slate-500">Sumber Dana:</span> {{ $reference['settlement_asset_code'] === '111' ? 'Kas' : ($reference['settlement_asset_code'] === '112' ? 'Bank' : ($reference['settlement_asset_name'] ?? '-')) }}</div>
                                                <div><span class="text-slate-500">Jumlah Dibayar:</span> Rp {{ number_format((int) ($reference['settlement_amount'] ?? 0), 0, ',', '.') }}</div>
                                                <div><span class="text-slate-500">Status:</span> Sudah Dibayar</div>
                                                <div><span class="text-slate-500">Referensi Settlement:</span> {{ $group->ref_id }}</div>
                                            </div>
                                        </details>
                                    @endif
                                </div>
                                <div class="text-right">
                                    <div class="flex items-center justify-end gap-2">
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold {{ $badgeClass }}">
                                            {{ $groupLabel }}
                                        </span>
                                        @if (! $totals['balanced'])
                                            <span class="inline-flex items-center rounded-full bg-rose-100 px-2 py-0.5 text-xs font-semibold text-rose-700">
                                                Tidak Seimbang
                                            </span>
                                        @endif
                                    </div>
                                    <div class="mt-2 text-xs text-slate-500">Tanggal Jurnal</div>
                                    <div class="text-sm font-semibold text-slate-800">{{ \Carbon\Carbon::parse($group->last_date)->format('d-m-Y') }}</div>
                                    @if (! $totals['balanced'])
                                        <div class="mt-1 text-xs text-rose-700">Periksa detail jurnal.</div>
                                    @endif
                                </div>
                            </div>
                        </div>
                        <x-ui.table>
                            <x-slot name="head">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Tanggal</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Keterangan</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Akun</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Debit</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Kredit</th>
                                </tr>
                            </x-slot>
                            @forelse ($entries as $entry)
                                @php
                                    $debitAmount = (float) ($entry->debit ?? 0);
                                    $creditAmount = (float) ($entry->kredit ?? 0);
                                    $keterangan = $entry->display_keterangan ?? $entry->keterangan ?? $entry->coa?->nama_akun ?? '-';
                                @endphp
                                <tr>
                                    <td class="px-4 py-3 text-slate-700">{{ optional($entry->tgl_jurnal)->format('d-m-Y') }}</td>
                                    <td class="px-4 py-3 text-slate-700">
                                        <div class="{{ ((float) ($entry->kredit ?? 0)) > 0 ? 'pl-4' : '' }}">
                                            {{ $entry->display_keterangan ?? ($entry->keterangan ?? ($entry->coa?->nama_akun ?? '-')) }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-slate-700">
                                        <div class="text-sm font-semibold text-slate-900">{{ $entry->kode_akun }}</div>
                                        <div class="text-xs text-slate-500">{{ $entry->coa?->nama_akun ?? '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-right text-slate-700">
                                        {{ $debitAmount > 0 ? number_format($debitAmount, 0, ',', '.') : '-' }}
                                    </td>
                                    <td class="px-4 py-3 text-right text-slate-700">
                                        {{ $creditAmount > 0 ? number_format($creditAmount, 0, ',', '.') : '-' }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-6 text-center text-sm text-slate-500">Tidak ada jurnal.</td>
                                </tr>
                            @endforelse
                            <tfoot class="bg-slate-50">
                                <tr>
                                    <td class="px-4 py-3 text-sm font-semibold text-slate-600" colspan="3">Total</td>
                                    <td class="px-4 py-3 text-right text-sm font-semibold text-slate-700">{{ number_format($totals['debit'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right text-sm font-semibold text-slate-700">{{ number_format($totals['credit'], 0, ',', '.') }}</td>
                                </tr>
                            </tfoot>
                        </x-ui.table>
                    </div>
                @empty
                    <div class="rounded-xl border border-dashed border-slate-200 px-6 py-10 text-center text-sm text-slate-500">
                        Tidak ada jurnal untuk filter ini.
                    </div>
                @endforelse
            </div>

            <div class="border-t border-slate-200 px-4 py-3">
                {{ $groups->links() }}
            </div>
        </div>
    </div>
</x-admin-layout>

<div id="cetak-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true">
    <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
        <div class="text-sm font-semibold text-slate-800">Cetak Jurnal Umum</div>
        <div class="mt-1 text-xs text-slate-500">Pilih periode laporan untuk PDF.</div>
        <form method="GET" action="{{ route('admin.laporan.jurnal-umum.cetak') }}" class="mt-4 space-y-3">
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
                <label class="text-xs font-semibold text-slate-700">Jenis</label>
                <select
                    name="ref_type"
                    class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700"
                >
                    <option value="">Semua</option>
                    <option value="sales" @selected(($filters['ref_type'] ?? '') === 'sales')>Penjualan</option>
                    <option value="qris_payout" @selected(($filters['ref_type'] ?? '') === 'qris_payout')>Pencairan QRIS ke Bank</option>
                    <option value="doctor_fee_settlement" @selected(($filters['ref_type'] ?? '') === 'doctor_fee_settlement')>Pembayaran Honor Dokter</option>
                </select>
            </div>
            @if (! empty($filters['q']))
                <input type="hidden" name="q" value="{{ $filters['q'] }}">
            @endif
            @if (! empty($filters['kode_akun']))
                <input type="hidden" name="kode_akun" value="{{ $filters['kode_akun'] }}">
            @endif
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
