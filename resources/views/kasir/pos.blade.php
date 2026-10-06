<x-kasir-pos-layout title="Kasir">

    @php
        $selectedId = $selected?->id_transaksi;
        $invoiceUrl = $selected ? route('kasir.transaksi.invoice', $selected) : null;
        $statusLabel = $selected?->status_pembayaran ?? null;
        $qrisStatus = $qrisPayment['status_pembayaran'] ?? null;
        $qrisHasPayment = ! empty($qrisPayment);
        $qrisIsInProgress = $qrisFlags['is_in_progress'] ?? false;
        $qrisIsFailed = $qrisFlags['is_failed'] ?? false;
        $canResetPayment = $selected && ($qrisIsInProgress || $qrisIsFailed);
        $isPaid = $selected
            && ($statusLabel === 'paid'
                || ($qrisStatus && in_array($qrisStatus, $settledStatuses ?? [], true)));
        $isPaidScreen = $isPaidScreen ?? false;
        $isPaid = $isPaid || $isPaidScreen;
        $cartEditingDisabled = ! $selected || $isLocked || $isPaid;
        $paymentActionDisabled = ! $selected || $paymentDisabled || $isPaidScreen;
        $cashPaymentDisabled = $paymentActionDisabled || $qrisIsInProgress;
    @endphp

    <div class="px-2 pb-6 sm:px-4 lg:px-6">
        <div class="grid w-full min-w-0 gap-6 lg:grid-cols-[220px_minmax(0,1fr)_280px] xl:grid-cols-[260px_minmax(0,1fr)_320px] 2xl:grid-cols-[300px_minmax(0,1fr)_340px]">
            <aside class="flex flex-col">
                <div class="flex flex-col rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex items-center justify-between shrink-0">
                        <h3 class="text-sm font-semibold text-slate-800">Transaksi draft</h3>
                        <span class="text-xs text-slate-500">{{ $transactions->count() }} daftar</span>
                    </div>
                    <div class="mt-3 max-h-[72vh] space-y-2 overflow-y-auto pr-1">
                        @forelse ($transactions as $trx)
                            @php
                                $isActive = $selectedId === $trx->id_transaksi;
                                $amount = $trx->total ?? $trx->subtotal ?? 0;
                                $kasirName = $trx->kasir?->user?->name ?? $trx->kasir?->id_kasir ?? '-';
                                $displayRef = $trx->display_ref ?? ($trx->no_transaksi ?? $trx->id_transaksi);
                            @endphp
                            <form method="POST" action="{{ route('kasir.pos.transaksi.select', $trx->id_transaksi) }}">
                                @csrf
                                <button
                                    type="submit"
                                    class="w-full rounded-xl border px-3 py-3 text-left transition-all {{ $isActive ? 'border-teal-500 bg-teal-50 shadow-sm' : 'border-slate-200 bg-white hover:border-slate-300 hover:shadow-sm' }}"
                                >
                                    <div class="flex items-start justify-between gap-2">
                                        <div>
                                            <div class="text-xs text-slate-500">#{{ $displayRef }}</div>
                                            <div class="mt-1 text-sm font-semibold text-slate-800">Rp {{ number_format($amount, 0, ',', '.') }}</div>
                                        </div>
                                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">
                                            {{ $trx->detail_transaksis_count }} item
                                        </span>
                                    </div>
                                    <div class="mt-2 text-xs text-slate-500">Kasir: {{ $kasirName }}</div>
                                </button>
                            </form>
                        @empty
                            <div class="rounded-lg border border-dashed border-slate-200 px-3 py-6 text-center text-xs text-slate-500">
                                Belum ada transaksi.
                            </div>
                        @endforelse
                    </div>
                    <div class="shrink-0 pt-3">
                        <form method="POST" action="{{ route('kasir.pos.transaksi.create') }}">
                            @csrf
                            <button
                                type="submit"
                                class="w-full rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:border-slate-300 hover:bg-slate-50"
                            >
                                + Penjualan
                            </button>
                        </form>
                    </div>
                </div>
            </aside>

            <section class="flex w-full min-w-0 max-w-none flex-col">
                <div class="flex w-full min-w-0 max-w-none flex-col rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex items-center justify-between gap-3 shrink-0">
                        <div class="flex flex-1 items-center gap-2">
                            <button
                                type="button"
                                data-open-product
                                data-cart-control="add-item"
                                class="flex w-full items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-600 shadow-sm hover:border-slate-300 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400"
                                @if ($cartEditingDisabled) disabled @endif
                            >
                                <span class="text-slate-400">Cari barang (Shift + Space)</span>
                            </button>
                            <button
                                type="button"
                                data-cancel-transaction
                                @if ($canResetPayment) data-reset-payment @endif
                                data-transaction-control="{{ $canResetPayment ? 'reset-payment' : 'delete' }}"
                                class="rounded-lg border border-rose-200 bg-white px-3 py-2 text-xs font-semibold text-rose-600 hover:border-rose-300 hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-60"
                                @if (! $selected || $isPaid || (! $canResetPayment && $isLocked)) disabled @endif
                            >
                                {{ $canResetPayment ? 'Reset Pembayaran' : 'Batalkan' }}
                            </button>
                        </div>
                        <button
                            type="button"
                            data-open-payment
                            class="inline-flex items-center gap-2 rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                            @if ($paymentActionDisabled) disabled @endif
                        >
                            Bayar <span class="text-xs font-normal opacity-80">(Ctrl + Enter)</span>
                        </button>
                    </div>

                    @if (session('pos_warning'))
                        <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800">
                            {{ session('pos_warning') }}
                        </div>
                    @endif

                    @if ($lockMessage)
                        <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800" data-read-only-notice>
                            {{ $lockMessage }}
                        </div>
                    @endif

                    @if ($paidTransaksi)
                        @php
                            $paidInvoiceUrl = route('kasir.transaksi.invoice', $paidTransaksi);
                            $paidDisplayRef = $paidTransaksi->display_ref ?? ($paidTransaksi->no_transaksi ?? $paidTransaksi->id_transaksi);
                        @endphp
                        <div class="mt-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                            <div class="font-semibold">Pembayaran berhasil.</div>
                            <div class="mt-1 text-xs text-emerald-700">
                                Transaksi {{ $paidDisplayRef }} sudah lunas.
                            </div>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <a
                                    href="{{ $paidInvoiceUrl }}"
                                    class="inline-flex items-center rounded-lg border border-emerald-200 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-50"
                                >
                                    Cetak Struk
                                </a>
                                <a
                                    href="{{ route('kasir.pos.index') }}"
                                    class="inline-flex items-center rounded-lg border border-emerald-200 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-50"
                                >
                                    Kembali ke POS
                                </a>
                            </div>
                        </div>
                    @endif

                    @if ($errors->any())
                        <div class="mt-4 rounded-lg border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">
                            {{ $errors->first() }}
                        </div>
                    @endif

                    @if ($materialLoadError)
                        <div class="mt-4 text-sm text-amber-700">{{ $materialLoadError }}</div>
                    @endif
                    @include('kasir.partials.racikan-billing')

                    <div class="mt-4">
                        @if (! $selected)
                            <div class="flex min-h-[320px] h-full items-center justify-center rounded-lg border border-dashed border-slate-200 px-6 py-10 text-center text-sm text-slate-500">
                                Pilih transaksi di sisi kiri untuk mulai.
                            </div>
                        @elseif ($cartItems->isEmpty())
                            <div class="flex min-h-[320px] h-full items-center justify-center rounded-lg border border-dashed border-slate-200 px-6 py-10 text-center text-sm text-slate-500">
                                Belum ada barang di transaksi ini.
                            </div>
                        @else
                            <div class="min-w-0">
                                <table class="w-full table-auto divide-y divide-slate-200">
                                    <thead class="bg-slate-50">
                                        <tr>
                                            <th class="px-4 py-2 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Barang</th>
                                            <th class="w-[120px] px-4 py-2 text-right text-xs font-semibold uppercase tracking-wider text-slate-600 whitespace-nowrap">Harga @</th>
                                            <th class="w-[90px] px-4 py-2 text-center text-xs font-semibold uppercase tracking-wider text-slate-600">Jumlah</th>
                                            <th class="w-[120px] px-4 py-2 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Satuan</th>
                                            <th class="w-[140px] px-4 py-2 text-right text-xs font-semibold uppercase tracking-wider text-slate-600 whitespace-nowrap">Subtotal</th>
                                            <th class="w-[110px] px-4 py-2 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 bg-white">
                                        @foreach ($cartItems->whereNull('rme_layanan_material_id') as $detail)
                                            <tr class="hover:bg-slate-50">
                                                <td class="px-4 py-2">
                                                    <div class="flex min-w-0 items-start gap-2 text-sm font-semibold text-slate-800">
                                                        <span class="min-w-0 flex-1 font-semibold leading-snug whitespace-normal break-words">
                                                            {{ $detail->nama_item_snapshot ?? $detail->item?->nama_item ?? '-' }}
                                                        </span>
                                                    </div>
                                                    <div class="mt-1 flex min-w-0 flex-wrap items-center gap-2 text-xs text-slate-500">
                                                        @if ($detail->racikan_component_type === null && $detail->rme_layanan_material_id === null)
                                                            <span class="min-w-0 whitespace-normal break-words">ID: {{ $detail->id_item ?? '-' }}</span>
                                                        @endif
                                                        @if ($detail->source === 'eresep')
                                                            <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">
                                                                E-Resep
                                                            </span>
                                                        @endif
                                                        @if (! empty($detail->keterangan))
                                                            <span class="min-w-0 whitespace-normal break-words text-xs text-slate-500">
                                                                {{ $detail->keterangan }}
                                                            </span>
                                                        @endif
                                                    </div>
                                                </td>
                                                <td class="px-4 py-2 text-right text-sm text-slate-700 tabular-nums whitespace-nowrap">
                                                    Rp {{ number_format($detail->harga_satuan ?? 0, 0, ',', '.') }}
                                                </td>
                                                <td class="px-4 py-2 text-center">
                                                    @php
                                                        $isServiceItem = ($detail->item?->tipe_item ?? '') === 'jasa'
                                                            || str_starts_with((string) $detail->id_item, 'JSA');
                                                        $defaultUnit = collect($detail->item?->itemUnits ?? [])
                                                            ->firstWhere('is_default', true)
                                                            ?? collect($detail->item?->itemUnits ?? [])->first();
                                                        $unitSelected = strtolower(
                                                            $detail->satuan_snapshot
                                                            ?? $defaultUnit?->satuan?->kode
                                                            ?? $detail->item?->satuan
                                                            ?? 'unit'
                                                        );
                                                    @endphp
                                                    <form
                                                        method="POST"
                                                        action="{{ route('kasir.pos.items.qty', [$selected->id_transaksi, $detail->id_detail]) }}"
                                                        class="flex items-center justify-center"
                                                        data-qty-form
                                                    >
                                                        @csrf
                                                        <input
                                                            type="number"
                                                            name="qty"
                                                            min="1"
                                                            value="{{ $detail->qty }}"
                                                            class="w-16 rounded-lg border border-slate-200 px-2 py-1 text-center text-sm tabular-nums focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200"
                                                            data-qty-input
                                                            data-cart-control="quantity"
                                                            @if ($cartEditingDisabled || $detail->racikan_component_type !== null || $detail->rme_layanan_material_id !== null) disabled @endif
                                                        />
                                                    </form>
                                                </td>
                                                <td class="px-4 py-2 text-sm text-slate-700">
                                                    @if ($isServiceItem)
                                                        <span class="text-slate-400">-</span>
                                                    @else
                                                        <span class="text-slate-700" data-cart-control="unit">
                                                            {{ strtoupper($unitSelected) }}
                                                        </span>
                                                    @endif
                                                </td>
                                                <td class="px-4 py-2 text-right text-sm font-semibold text-slate-800 tabular-nums whitespace-nowrap">
                                                    Rp {{ number_format($detail->subtotal ?? 0, 0, ',', '.') }}
                                                </td>
                                                <td class="px-4 py-2 text-right whitespace-nowrap">
                                                    <form
                                                        method="POST"
                                                        action="{{ route('kasir.pos.items.remove', [$selected->id_transaksi, $detail->id_detail]) }}"
                                                    >
                                                        @csrf
                                                        <button
                                                            type="submit"
                                                            data-cart-control="remove-item"
                                                            class="inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1 text-xs font-semibold text-red-700 hover:bg-red-100 whitespace-nowrap"
                                                            @if ($cartEditingDisabled || $detail->racikan_component_type !== null || $detail->rme_layanan_material_id !== null) disabled @endif
                                                        >
                                                            Hapus
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                            @if ($detail->rme_layanan_id)
                                                @include('kasir.partials.rme-material-billing', ['materials' => $rmeMaterials->where('service_id', $detail->rme_layanan_id)])
                                            @endif
                                        @endforeach
                                        @foreach ($rmeMaterials->groupBy('service_id') as $serviceId => $materials)
                                            @if (! $cartItems->contains('rme_layanan_id', $serviceId))
                                                <tr class="bg-slate-50"><td colspan="6" class="px-4 py-2 text-sm font-semibold text-slate-800">{{ $materials->first()['service_name'] }}</td></tr>
                                                @include('kasir.partials.rme-material-billing', ['materials' => $materials])
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>

                    <div class="mt-4 shrink-0 border-t border-slate-200 pt-4">
                        <div class="flex items-center justify-between text-sm text-slate-600">
                            <span>Subtotal</span>
                            <span class="font-semibold text-slate-800">Rp {{ number_format($summary['subtotal'], 0, ',', '.') }}</span>
                        </div>
                        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
                            <span>Diskon</span>
                            <form
                                method="POST"
                                action="{{ $selected ? route('kasir.pos.transaksi.discount', $selected->id_transaksi) : '#' }}"
                                class="flex flex-wrap items-center justify-end gap-2"
                            >
                                @csrf
                                <div class="flex items-center rounded-lg border border-slate-200 bg-white px-2 py-1">
                                    <input
                                        type="number"
                                        name="discount_percent"
                                        min="0"
                                        max="100"
                                        step="0.01"
                                        value="{{ old('discount_percent', $summary['discount_percent'] ?? ($selected?->diskon ?? 0)) }}"
                                        class="w-20 border-0 p-0 text-xs text-slate-700 focus:ring-0"
                                        placeholder="Diskon (%)"
                                        data-cart-control="discount-input"
                                        @if ($cartEditingDisabled) disabled @endif
                                    />
                                </div>
                                <button
                                    type="submit"
                                    data-cart-control="discount-apply"
                                    class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-60"
                                    @if ($cartEditingDisabled) disabled @endif
                                >
                                    Apply
                                </button>
                                <span class="text-sm font-semibold text-slate-800">
                                    Rp {{ number_format($summary['diskon'], 0, ',', '.') }}
                                </span>
                            </form>
                        </div>
                        <div class="mt-3 flex items-center justify-between text-base font-semibold text-slate-900">
                            <span>Total</span>
                            <span class="text-lg">Rp {{ number_format($summary['total'], 0, ',', '.') }}</span>
                        </div>
                        @if ($invoiceUrl && $isPaid)
                            <a
                                href="{{ $invoiceUrl }}"
                                class="mt-3 inline-flex w-full items-center justify-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Cetak Invoice
                            </a>
                        @endif
                    </div>
                </div>
            </section>

            <aside class="flex flex-col">
                <div class="flex flex-col rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-slate-800">Kunjungan siap kasir</h3>
                        <span class="text-xs text-slate-500">{{ $rmeVisits->count() }} kunjungan</span>
                    </div>
                    <div class="mt-4 max-h-[72vh] space-y-3 overflow-y-auto pr-1">
                        @forelse ($rmeVisits as $rme)
                            @php
                                $pasienLabel = $rme->pasien?->nama_pasien ?? $rme->pasien?->no_rm ?? $rme->id_pasien ?? '-';
                                $dokterLabel = $rme->dokter?->user?->name ?? $rme->dokter?->nama_dokter ?? $rme->id_dokter ?? '-';
                                $eresepStatus = $rme->eResep?->status_eresep;
                                $hasFinalEresep = $eresepStatus === 'final';
                                $badgeText = $hasFinalEresep ? 'Ada e-Resep' : 'Tanpa e-Resep';
                                $badgeClass = $hasFinalEresep ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600';
                                $detailItems = [];
                                if ($hasFinalEresep) {
                                    $detailItems = $rme->eResep?->items?->map(function ($item) {
                                        return [
                                            'nama' => $item->nama_item_snapshot ?? $item->item?->nama_item ?? '-',
                                            'qty' => (int) ($item->qty ?? 1),
                                            'satuan' => $item->satuan_snapshot ?? $item->item?->satuan ?? '-',
                                            'aturan_pakai' => $item->aturan_pakai ?? '-',
                                            'dosis' => $item->dosis ?? '-',
                                            'catatan' => $item->catatan_item ?? '-',
                                        ];
                                    })->values()->toArray() ?? [];
                                }
                                $detailPayload = [
                                    'id_rme' => $rme->id_rme,
                                    'pasien' => $pasienLabel,
                                    'dokter' => $dokterLabel,
                                    'tanggal' => optional($rme->tgl_kunjungan)->format('d-m-Y') ?? '-',
                                    'status' => $hasFinalEresep ? 'final' : 'none',
                                    'items' => $detailItems,
                                ];
                            @endphp
                            <div class="rounded-xl border border-slate-200 bg-white px-3 py-3 text-xs shadow-sm">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="text-slate-500">RME {{ $rme->id_rme }}</div>
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $badgeClass }}">
                                        {{ $badgeText }}
                                    </span>
                                </div>
                                <div class="mt-1 font-semibold text-slate-800">{{ $pasienLabel }}</div>
                                <div class="mt-1 text-slate-500">Dokter: {{ $dokterLabel }}</div>
                                <div class="mt-1 text-slate-500">Kunjungan: {{ optional($rme->tgl_kunjungan)->format('d-m-Y') }}</div>
                                <div class="mt-3 flex gap-2">
                                    <form method="POST" action="{{ route('kasir.pos.transaksi.create') }}" class="flex-1">
                                        @csrf
                                        <input type="hidden" name="id_rme" value="{{ $rme->id_rme }}">
                                        @if ($selectedId)
                                            <input type="hidden" name="selected_transaksi_id" value="{{ $selectedId }}">
                                        @endif
                                        <button
                                            type="submit"
                                            data-cart-control="rme-sync"
                                            class="w-full rounded-lg bg-teal-600 px-3 py-2 text-[11px] font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                                            @if ($selected && ($isLocked || $isPaid)) disabled @endif
                                        >
                                            Pilih
                                        </button>
                                    </form>
                                    <button
                                        type="button"
                                        class="rounded-lg border border-slate-200 px-3 py-2 text-[11px] font-semibold text-slate-700 hover:bg-slate-50"
                                        data-rme-detail='@json($detailPayload)'
                                    >
                                        Detail
                                    </button>
                                </div>
                            </div>
                        @empty
                            <div class="rounded-lg border border-dashed border-slate-200 px-3 py-6 text-center text-xs text-slate-500">
                                Belum ada RME final.
                            </div>
                        @endforelse
                    </div>
                </div>
            </aside>
        </div>
    </div>

    <div
        id="drawer-overlay"
        class="fixed inset-0 z-40 hidden bg-slate-900/30 backdrop-blur-sm"
        data-overlay
    ></div>

    <div
        id="cancel-modal"
        class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-sm rounded-xl bg-white p-5 shadow-xl">
            <div class="text-sm font-semibold text-slate-800">Batalkan Transaksi</div>
            <div class="mt-2 text-sm text-slate-600">
                Transaksi ini masih draft dan akan dihapus permanen.
            </div>
            <div class="mt-5 flex items-center justify-end gap-2">
                <button
                    type="button"
                    data-cancel-close
                    class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50"
                >
                    Batal
                </button>
                <button
                    type="button"
                    data-cancel-confirm
                    class="rounded-lg bg-rose-600 px-3 py-2 text-xs font-semibold text-white hover:bg-rose-700 disabled:cursor-not-allowed disabled:bg-rose-300"
                >
                    Hapus Transaksi
                </button>
            </div>
        </div>
    </div>

    <div
        id="rme-detail-modal"
        class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-lg rounded-xl bg-white p-5 shadow-xl">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-sm font-semibold text-slate-800" data-rme-detail-title>Detail Kunjungan</div>
                    <div class="mt-1 text-xs text-slate-500" data-rme-detail-subtitle>-</div>
                </div>
                <button
                    type="button"
                    data-rme-detail-close
                    class="rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-600 hover:bg-slate-50"
                >
                    Tutup
                </button>
            </div>
            <div class="mt-4 space-y-3 text-sm">
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                    <div class="text-xs text-slate-500">Pasien</div>
                    <div class="font-semibold text-slate-800" data-rme-detail-pasien>-</div>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                    <div class="text-xs text-slate-500">Dokter</div>
                    <div class="font-semibold text-slate-800" data-rme-detail-dokter>-</div>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                    <div class="text-xs text-slate-500">Tanggal Kunjungan</div>
                    <div class="font-semibold text-slate-800" data-rme-detail-tanggal>-</div>
                </div>
                <div class="rounded-lg border border-slate-200 bg-white px-3 py-3">
                    <div class="text-xs font-semibold uppercase tracking-wider text-slate-500">Resep</div>
                    <div class="mt-2 space-y-2 text-xs text-slate-600" data-rme-detail-items>
                        <div class="rounded-lg border border-dashed border-slate-200 px-3 py-4 text-center text-xs text-slate-500">
                            Tidak ada data.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <aside
        id="drawer"
        class="fixed right-0 top-0 z-50 hidden h-full w-full max-w-[420px] translate-x-full transform bg-white shadow-xl transition-transform duration-200"
    >
        <div class="flex h-full flex-col">
            <div class="border-b border-slate-200 px-5 py-4">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-slate-800" data-drawer-title>Drawer</h3>
                        <p class="text-xs text-slate-500" data-drawer-subtitle>Gunakan untuk cari barang atau pembayaran.</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button" data-close-drawer class="rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-600 hover:bg-slate-50">
                            Tutup
                        </button>
                    </div>
                </div>
            </div>

            <div class="flex-1 overflow-y-auto">
                <div id="drawer-products" class="hidden p-5">
                    <div class="flex items-center gap-2">
                        <input
                            id="product-search-input"
                            type="text"
                            placeholder="Cari barang..."
                            data-cart-control="product-search-input"
                            class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200"
                            @if ($cartEditingDisabled) disabled @endif
                        />
                        <button
                            type="button"
                            id="product-search-button"
                            data-cart-control="product-search-button"
                            class="rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white hover:bg-teal-700"
                            @if ($cartEditingDisabled) disabled @endif
                        >
                            Cari
                        </button>
                    </div>

                    <div class="mt-4 flex items-center gap-2 text-xs font-semibold text-slate-600">
                        <button class="rounded-full bg-teal-50 px-3 py-1 text-teal-700">Barang</button>
                        <button class="rounded-full border border-slate-200 px-3 py-1 text-slate-400" disabled>Paket barang</button>
                    </div>

                    <div class="mt-4 space-y-3" id="product-results">
                        <div class="rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
                            Menampilkan daftar barang.
                        </div>
                    </div>
                    <div id="product-error" class="mt-3 hidden rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700"></div>
                    <div class="mt-3">
                        <button
                            type="button"
                            id="product-load-more"
                            class="hidden w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            Load more
                        </button>
                    </div>
                </div>

                <div id="drawer-payment" class="hidden p-5">
                    <div class="rounded-xl bg-slate-50 px-4 py-4 text-center">
                        <div class="text-xs text-slate-500">Total</div>
                        <div class="mt-1 text-3xl font-bold text-slate-900">Rp {{ number_format($summary['total'], 0, ',', '.') }}</div>
                    </div>

                    <div class="mt-5 grid gap-2">
                        <button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" data-payment-tab="cash">Tunai</button>
                        <button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" data-payment-tab="qris">QRIS</button>
                        <button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-400" disabled>Transfer</button>
                    </div>

                    <div id="payment-cash" class="mt-5 hidden">
                        <label class="text-xs font-semibold text-slate-600">Jumlah yang dibayar</label>
                        <input
                            id="cash-amount"
                            type="number"
                            min="0"
                            class="mt-2 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200"
                            placeholder="0"
                            data-payment-control="cash-amount"
                            @if ($cashPaymentDisabled) disabled @endif
                        />
                        <div class="mt-3 flex flex-wrap gap-2">
                            <button type="button" class="rounded-full border border-slate-200 px-3 py-1 text-xs text-slate-600" data-cash-quick="exact">Uang pas</button>
                            <button type="button" class="rounded-full border border-slate-200 px-3 py-1 text-xs text-slate-600" data-cash-quick="60000">60.000</button>
                            <button type="button" class="rounded-full border border-slate-200 px-3 py-1 text-xs text-slate-600" data-cash-quick="100000">100.000</button>
                        </div>
                        <div class="mt-4 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">
                            Kembali: <span id="cash-change" class="font-semibold">Rp 0</span>
                        </div>
                        <button
                            type="button"
                            id="cash-pay-button"
                            data-payment-control="cash-submit"
                            class="mt-4 w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                            @if ($cashPaymentDisabled) disabled @endif
                        >
                            Proses Tunai
                        </button>
                    </div>

                    <div id="payment-qris" class="mt-5 hidden">
                        @if ($paymentDisabled)
                            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-3 text-sm text-emerald-700">
                                Lunas. Pembayaran sudah selesai.
                            </div>
                        @elseif ($qrisHasPayment && $qrisIsInProgress)
                            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-3 text-sm text-amber-800">
                                QRIS sudah dibuat • Menunggu pembayaran.
                                @if (! empty($qrisPayment['order_id']))
                                    <div class="mt-1 text-xs text-amber-700">Order ID: {{ $qrisPayment['order_id'] }}</div>
                                @endif
                                @if (! empty($qrisPayment['created_at']))
                                    <div class="mt-1 text-xs text-amber-700">Dibuat: {{ $qrisPayment['created_at'] }}</div>
                                @endif
                                <div class="mt-1 text-xs text-amber-700">Keranjang terkunci selama menunggu pembayaran.</div>
                            </div>
                            <button
                                type="button"
                                id="qris-pay-button"
                                data-qris-action="continue"
                                class="mt-4 w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                                @if (! $selected || $paymentDisabled) disabled @endif
                            >
                                Lanjutkan pembayaran
                            </button>
                            <button
                                type="button"
                                id="qris-status-button"
                                class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-60"
                                @if (! $selected || $paymentDisabled) disabled @endif
                            >
                                Cek Status QRIS
                            </button>
                        @elseif ($qrisHasPayment && $qrisIsFailed)
                            <div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-3 text-sm text-rose-700">
                                QRIS kadaluarsa/gagal. Silakan buat QRIS baru.
                                @if (! empty($qrisPayment['order_id']))
                                    <div class="mt-1 text-xs text-rose-600">Order ID terakhir: {{ $qrisPayment['order_id'] }}</div>
                                @endif
                            </div>
                            <button
                                type="button"
                                id="qris-pay-button"
                                data-qris-action="retry"
                                class="mt-4 w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                                @if (! $selected || $paymentDisabled) disabled @endif
                            >
                                Buat QRIS baru
                            </button>
                        @else
                            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-3 text-sm text-slate-600">
                                QRIS akan dibuat untuk transaksi ini.
                            </div>
                            <button
                                type="button"
                                id="qris-pay-button"
                                data-qris-action="create"
                                class="mt-4 w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                                @if (! $selected || $paymentDisabled) disabled @endif
                            >
                                Buat QRIS
                            </button>
                        @endif
                        <div id="qris-result" class="mt-4 hidden rounded-lg border border-slate-200 bg-white px-3 py-3 text-xs text-slate-600"></div>
                    </div>

                </div>
            </div>
        </div>
    </aside>

    <script
        src="https://app.sandbox.midtrans.com/snap/snap.js"
        data-client-key="{{ config('midtrans.client_key') }}"
    ></script>

    <script>
        (function () {
            const drawer = document.getElementById('drawer');
            const overlay = document.getElementById('drawer-overlay');
            const openProduct = document.querySelector('[data-open-product]');
            const openPayment = document.querySelector('[data-open-payment]');
            const cancelButton = document.querySelector('[data-cancel-transaction]');
            const resetPaymentButton = document.querySelector('[data-reset-payment]');
            const cancelModal = document.getElementById('cancel-modal');
            const cancelClose = document.querySelector('[data-cancel-close]');
            const cancelConfirm = document.querySelector('[data-cancel-confirm]');
            const rmeDetailModal = document.getElementById('rme-detail-modal');
            const rmeDetailClose = document.querySelector('[data-rme-detail-close]');
            const rmeDetailTitle = document.querySelector('[data-rme-detail-title]');
            const rmeDetailSubtitle = document.querySelector('[data-rme-detail-subtitle]');
            const rmeDetailPasien = document.querySelector('[data-rme-detail-pasien]');
            const rmeDetailDokter = document.querySelector('[data-rme-detail-dokter]');
            const rmeDetailTanggal = document.querySelector('[data-rme-detail-tanggal]');
            const rmeDetailItems = document.querySelector('[data-rme-detail-items]');
            const closeButton = document.querySelector('[data-close-drawer]');
            const drawerTitle = document.querySelector('[data-drawer-title]');
            const drawerSubtitle = document.querySelector('[data-drawer-subtitle]');
            const productSection = document.getElementById('drawer-products');
            const paymentSection = document.getElementById('drawer-payment');
            const searchInput = document.getElementById('product-search-input');
            const searchButton = document.getElementById('product-search-button');
            const resultsContainer = document.getElementById('product-results');
            const loadMoreButton = document.getElementById('product-load-more');
            const productError = document.getElementById('product-error');
            const cashAmount = document.getElementById('cash-amount');
            const cashChange = document.getElementById('cash-change');
            const cashPayButton = document.getElementById('cash-pay-button');
            const qrisPayButton = document.getElementById('qris-pay-button');
            const qrisStatusButton = document.getElementById('qris-status-button');
            const qrisResult = document.getElementById('qris-result');
            const paymentTabs = document.querySelectorAll('[data-payment-tab]');
            const paymentCash = document.getElementById('payment-cash');
            const paymentQris = document.getElementById('payment-qris');
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
            const selectedId = @json($selectedId);
            const totalAmount = @json($summary['total']);
            const qrisPayment = @json($qrisPayment);
            const paymentDisabled = @json($paymentDisabled);
            const isPaid = @json($isPaid);
            const isLocked = @json($isLocked);
            const cartEditingDisabled = @json($cartEditingDisabled);
            let nextItemPage = null;

            const qtyForms = document.querySelectorAll('[data-qty-form]');
            qtyForms.forEach((form) => {
                const input = form.querySelector('[data-qty-input]');
                const unitSelect = form.querySelector('[data-qty-unit]');
                if (!input) return;

                let lastValue = input.value;
                input.addEventListener('focus', () => {
                    lastValue = input.value;
                });
                input.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        form.requestSubmit();
                    }
                });
                input.addEventListener('blur', () => {
                    if (form.dataset.submitting === 'true') return;
                    if (input.value === lastValue) return;
                    form.requestSubmit();
                });
                unitSelect?.addEventListener('change', () => {
                    if (form.dataset.submitting === 'true') return;
                    form.requestSubmit();
                });
                form.addEventListener('submit', () => {
                    form.dataset.submitting = 'true';
                    window.setTimeout(() => {
                        delete form.dataset.submitting;
                    }, 1000);
                });
            });

            const openDrawer = (mode) => {
                if (!drawer || !overlay) {
                    return;
                }
                drawer.classList.remove('hidden');
                overlay.classList.remove('hidden');
                requestAnimationFrame(() => drawer.classList.remove('translate-x-full'));

                if (productSection) productSection.classList.add('hidden');
                if (paymentSection) paymentSection.classList.add('hidden');

                if (mode === 'payment') {
                    if (drawerTitle) drawerTitle.textContent = 'Pembayaran';
                    if (drawerSubtitle) drawerSubtitle.textContent = 'Pilih metode pembayaran.';
                    paymentSection?.classList.remove('hidden');
                    setPaymentTab('cash');
                } else {
                    if (drawerTitle) drawerTitle.textContent = 'Cari barang';
                    if (drawerSubtitle) drawerSubtitle.textContent = 'Tambahkan barang ke keranjang.';
                    productSection?.classList.remove('hidden');
                    setTimeout(() => searchInput?.focus(), 50);
                    runSearch();
                }
            };

            const closeDrawer = () => {
                if (!drawer || !overlay) {
                    return;
                }
                drawer.classList.add('translate-x-full');
                overlay.classList.add('hidden');
                setTimeout(() => drawer.classList.add('hidden'), 200);
            };

            const setPaymentTab = (tab) => {
                if (paymentCash) paymentCash.classList.toggle('hidden', tab !== 'cash');
                if (paymentQris) paymentQris.classList.toggle('hidden', tab !== 'qris');
            };

            const openCancelModal = () => {
                if (!cancelModal) {
                    return;
                }
                cancelModal.classList.remove('hidden');
                cancelModal.classList.add('flex');
            };

            const closeCancelModal = () => {
                if (!cancelModal) {
                    return;
                }
                cancelModal.classList.add('hidden');
                cancelModal.classList.remove('flex');
            };

            const openRmeDetail = (payload) => {
                if (!rmeDetailModal) {
                    return;
                }
                if (rmeDetailTitle) {
                    rmeDetailTitle.textContent = `Detail Kunjungan - RME ${payload.id_rme || '-'}`;
                }
                if (rmeDetailSubtitle) {
                    rmeDetailSubtitle.textContent = payload.status === 'final'
                        ? 'e-Resep final tersedia'
                        : (payload.status === 'draft' ? 'e-Resep belum final' : 'Tanpa e-Resep');
                }
                if (rmeDetailPasien) rmeDetailPasien.textContent = payload.pasien || '-';
                if (rmeDetailDokter) rmeDetailDokter.textContent = payload.dokter || '-';
                if (rmeDetailTanggal) rmeDetailTanggal.textContent = payload.tanggal || '-';
                if (rmeDetailItems) {
                    rmeDetailItems.innerHTML = '';
                    if (payload.status !== 'final') {
                        const empty = document.createElement('div');
                        empty.className = 'rounded-lg border border-dashed border-slate-200 px-3 py-4 text-center text-xs text-slate-500';
                        empty.textContent = payload.status === 'draft'
                            ? 'e-Resep belum final (menunggu dokter).'
                            : 'Kunjungan tanpa resep obat.';
                        rmeDetailItems.appendChild(empty);
                    } else if (!Array.isArray(payload.items) || payload.items.length === 0) {
                        const empty = document.createElement('div');
                        empty.className = 'rounded-lg border border-dashed border-slate-200 px-3 py-4 text-center text-xs text-slate-500';
                        empty.textContent = 'Tidak ada item resep.';
                        rmeDetailItems.appendChild(empty);
                    } else {
                        payload.items.forEach((item) => {
                            const row = document.createElement('div');
                            row.className = 'rounded-lg border border-slate-200 bg-slate-50 px-3 py-2';
                            row.innerHTML = `
                                <div class="font-semibold text-slate-800">${item.nama || '-'}</div>
                                <div class="mt-1 text-xs text-slate-500">Qty: ${item.qty ?? 1} ${item.satuan || ''}</div>
                                <div class="mt-1 text-xs text-slate-500">Dosis: ${item.dosis || '-'}</div>
                                <div class="mt-1 text-xs text-slate-500">Aturan pakai: ${item.aturan_pakai || '-'}</div>
                                <div class="mt-1 text-xs text-slate-500">Catatan: ${item.catatan || '-'}</div>
                            `;
                            rmeDetailItems.appendChild(row);
                        });
                    }
                }
                rmeDetailModal.classList.remove('hidden');
                rmeDetailModal.classList.add('flex');
            };

            const closeRmeDetail = () => {
                if (!rmeDetailModal) {
                    return;
                }
                rmeDetailModal.classList.add('hidden');
                rmeDetailModal.classList.remove('flex');
            };

            const resetPayment = () => {
                if (!selectedId) {
                    return;
                }
                if (!confirm('Reset pembayaran QRIS? Anda bisa membuat QRIS baru setelah ini.')) {
                    return;
                }
                fetch(`{{ route('kasir.pos.transaksi.reset-payment', '__ID__') }}`.replace('__ID__', selectedId), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken || '',
                        Accept: 'application/json',
                    },
                }).then(() => window.location.reload());
            };

            const syncQrisStatus = () => {
                if (!selectedId || !qrisStatusButton) {
                    return;
                }
                qrisStatusButton.disabled = true;
                showQrisMessage('Memeriksa status QRIS...');
                fetch(`{{ route('kasir.pos.transaksi.sync-qris-status', '__ID__') }}`.replace('__ID__', selectedId), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken || '',
                        Accept: 'application/json',
                    },
                }).then(async (response) => {
                    const payload = await response.json().catch(() => ({}));
                    if (!response.ok || payload.success === false) {
                        showQrisMessage(payload.message || 'Status QRIS belum dapat disinkronkan.');
                        qrisStatusButton.disabled = false;
                        return;
                    }
                    if (payload.transaksi_status === 'paid') {
                        window.location.href = `{{ route('kasir.pos.index') }}?paid=${encodeURIComponent(selectedId)}`;
                        return;
                    }
                    window.location.reload();
                }).catch(() => {
                    showQrisMessage('Gagal memeriksa status QRIS.');
                    qrisStatusButton.disabled = false;
                });
            };

            openProduct?.addEventListener('click', () => openDrawer('product'));
            openPayment?.addEventListener('click', () => openDrawer('payment'));
            closeButton?.addEventListener('click', closeDrawer);
            overlay?.addEventListener('click', closeDrawer);
            if (resetPaymentButton) {
                resetPaymentButton.addEventListener('click', () => {
                    if (!selectedId || isPaid) {
                        return;
                    }
                    resetPayment();
                });
            } else {
                cancelButton?.addEventListener('click', () => {
                    if (!selectedId || isLocked || isPaid) {
                        return;
                    }
                    openCancelModal();
                });
            }
            qrisStatusButton?.addEventListener('click', syncQrisStatus);
            cancelClose?.addEventListener('click', closeCancelModal);
            cancelModal?.addEventListener('click', (event) => {
                if (event.target === cancelModal) {
                    closeCancelModal();
                }
            });
            rmeDetailClose?.addEventListener('click', closeRmeDetail);
            rmeDetailModal?.addEventListener('click', (event) => {
                if (event.target === rmeDetailModal) {
                    closeRmeDetail();
                }
            });
            cancelConfirm?.addEventListener('click', () => {
                if (!selectedId || isLocked || isPaid) {
                    return;
                }
                if (cancelConfirm) {
                    cancelConfirm.disabled = true;
                }
                fetch(`{{ route('kasir.pos.transaksi.destroy', '__ID__') }}`.replace('__ID__', selectedId), {
                    method: 'DELETE',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken || '',
                        Accept: 'application/json',
                    },
                }).then(async (response) => {
                    if (response.ok) {
                        window.location.href = '{{ route('kasir.pos.index') }}';
                        return;
                    }
                    const payload = await response.json().catch(() => ({}));
                    const message = payload.message || 'Gagal membatalkan transaksi.';
                    closeCancelModal();
                    alert(message);
                }).finally(() => {
                    if (cancelConfirm) {
                        cancelConfirm.disabled = false;
                    }
                });
            });

            document.addEventListener('keydown', (event) => {
                const isInput = ['INPUT', 'TEXTAREA'].includes(event.target.tagName);
                if (event.key === 'Escape') {
                    closeDrawer();
                    closeRmeDetail();
                }
                if (event.shiftKey && event.code === 'Space' && !isInput) {
                    event.preventDefault();
                    openDrawer('product');
                }
                if (event.ctrlKey && event.key === 'Enter') {
                    event.preventDefault();
                    if (openPayment && !openPayment.disabled) {
                        openDrawer('payment');
                    }
                }
            });

            const renderResults = (items, options = {}) => {
                if (!resultsContainer) {
                    return;
                }
                if (productError) {
                    productError.classList.add('hidden');
                    productError.textContent = '';
                }
                const append = options.append === true;
                const nextPage = options.nextPage ?? null;

                if (!append) {
                    resultsContainer.innerHTML = '';
                }

                if (!items.length && !append) {
                    const empty = document.createElement('div');
                    empty.className = 'rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500';
                    empty.textContent = 'Tidak ada hasil.';
                    resultsContainer.appendChild(empty);
                    if (loadMoreButton) {
                        loadMoreButton.classList.add('hidden');
                    }
                    return;
                }

                items.forEach((item) => {
                    const card = document.createElement('div');
                    card.className = 'rounded-xl border border-slate-200 bg-white p-3 shadow-sm';
                    const price = new Intl.NumberFormat('id-ID').format(item.harga_default || 0);
                    const badge = item.is_active ? 'Aktif' : 'Nonaktif';
                    const disabled = cartEditingDisabled ? 'disabled' : '';
                    const disabledClass = cartEditingDisabled ? 'opacity-60 cursor-not-allowed' : '';
                    card.innerHTML = `
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="text-sm font-semibold text-slate-800">${item.nama_item}</div>
                                <div class="mt-1 text-xs text-slate-500">Satuan: ${item.satuan || '-'}</div>
                            </div>
                            <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-600">${badge}</span>
                        </div>
                        <div class="mt-3 flex items-center justify-between">
                            <div class="text-sm font-semibold text-slate-800">Rp ${price}</div>
                            <button ${disabled} class="rounded-lg bg-teal-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-700 ${disabledClass}" data-add-item="${item.id_item}">
                                + ${item.satuan || 'item'}
                            </button>
                        </div>
                    `;
                    resultsContainer.appendChild(card);
                });

                nextItemPage = nextPage;
                if (loadMoreButton) {
                    if (nextItemPage) {
                        loadMoreButton.classList.remove('hidden');
                    } else {
                        loadMoreButton.classList.add('hidden');
                    }
                }
            };

            const runSearch = (options = {}) => {
                const query = searchInput?.value.trim() ?? '';
                const page = options.page ?? 1;
                const append = options.append === true;
                if (!selectedId || cartEditingDisabled) {
                    return;
                }
                fetch(`{{ route('kasir.pos.items.search') }}?q=${encodeURIComponent(query)}&page=${page}`)
                    .then((response) => (response.ok ? response.json() : []))
                    .then((data) => {
                        if (Array.isArray(data)) {
                            renderResults(data, { append, nextPage: null });
                            return;
                        }
                        renderResults(Array.isArray(data.items) ? data.items : [], {
                            append,
                            nextPage: data.next_page || null,
                        });
                    })
                    .catch(() => renderResults([], { append: false, nextPage: null }));
            };

            searchButton?.addEventListener('click', () => runSearch({ page: 1, append: false }));
            searchInput?.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    runSearch({ page: 1, append: false });
                }
            });
            loadMoreButton?.addEventListener('click', () => {
                if (!nextItemPage) {
                    return;
                }
                runSearch({ page: nextItemPage, append: true });
            });

            document.querySelectorAll('[data-rme-detail]').forEach((button) => {
                button.addEventListener('click', () => {
                    const payload = button.getAttribute('data-rme-detail');
                    if (!payload) {
                        return;
                    }
                    try {
                        const parsed = JSON.parse(payload);
                        openRmeDetail(parsed);
                    } catch (_) {
                        alert('Gagal membuka detail kunjungan.');
                    }
                });
            });

            resultsContainer?.addEventListener('click', (event) => {
                if (cartEditingDisabled) {
                    return;
                }
                const target = event.target.closest('[data-add-item]');
                if (!target || !selectedId) {
                    return;
                }
                const itemId = target.getAttribute('data-add-item');
                fetch(`{{ route('kasir.pos.items.add', '__ID__') }}`.replace('__ID__', selectedId), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken || '',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({ id_item: itemId }),
                }).then(async (response) => {
                    if (response.ok) {
                        window.location.reload();
                        return;
                    }
                    const payload = await response.json().catch(() => ({}));
                    const message = payload.message || 'Gagal menambahkan item. Coba lagi.';
                    if (productError) {
                        productError.textContent = message;
                        productError.classList.remove('hidden');
                    }
                });
            });

            const updateChange = (value) => {
                const change = Math.max((value || 0) - totalAmount, 0);
                if (cashChange) {
                    cashChange.textContent = `Rp ${new Intl.NumberFormat('id-ID').format(change)}`;
                }
            };

            cashAmount?.addEventListener('input', () => {
                const value = parseInt(cashAmount.value || '0', 10);
                updateChange(value);
            });

            document.querySelectorAll('[data-cash-quick]').forEach((button) => {
                button.addEventListener('click', () => {
                    if (!cashAmount) return;
                    const value = button.getAttribute('data-cash-quick');
                    const amount = value === 'exact' ? totalAmount : parseInt(value, 10);
                    cashAmount.value = amount;
                    updateChange(amount);
                });
            });

            cashPayButton?.addEventListener('click', () => {
                if (!selectedId) return;
                fetch(`{{ route('kasir.transaksi.pay-cash', '__ID__') }}`.replace('__ID__', selectedId), {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken || '',
                    },
                }).then(async (response) => {
                    const payload = await response.json().catch(() => ({}));
                    if (response.ok && payload.success) {
                        window.location.href = `{{ route('kasir.pos.index') }}?paid=${encodeURIComponent(selectedId)}`;
                        return;
                    }
                    window.location.reload();
                });
            });

            const showQrisMessage = (message) => {
                if (!qrisResult) {
                    return;
                }
                if (!message) {
                    qrisResult.classList.add('hidden');
                    qrisResult.textContent = '';
                    return;
                }
                qrisResult.classList.remove('hidden');
                qrisResult.textContent = message;
            };

            const openSnap = (snapToken) => {
                if (!snapToken || !window.snap?.pay) {
                    showQrisMessage('Snap tidak tersedia. Coba buat QRIS baru.');
                    return;
                }
                window.snap.pay(snapToken, {
                    onSuccess: () => {
                        if (selectedId) {
                            window.location.href = `{{ route('kasir.pos.index') }}?paid=${encodeURIComponent(selectedId)}`;
                            return;
                        }
                        window.location.reload();
                    },
                    onPending: () => {},
                    onError: () => showQrisMessage('Gagal memproses QRIS.'),
                    onClose: () => {},
                });
            };

            const requestQris = () => {
                if (!selectedId || paymentDisabled) return;
                fetch(`{{ route('kasir.transaksi.pay-qris', '__ID__') }}`.replace('__ID__', selectedId), {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken || '',
                        Accept: 'application/json',
                    },
                })
                    .then(async (response) => {
                        const payload = await response.json().catch(() => ({}));
                        if (!response.ok || payload.success === false) {
                            showQrisMessage(payload.message || 'Gagal membuat QRIS.');
                            return;
                        }
                        const snapToken = payload.snap_token || payload.pembayaran?.snap_token;
                        const redirectUrl = payload.redirect_url;

                        if (snapToken) {
                            openSnap(snapToken);
                            return;
                        }

                        if (redirectUrl) {
                            window.location.href = redirectUrl;
                            return;
                        }

                        showQrisMessage(payload.order_id
                            ? `QRIS dibuat. Order ID: ${payload.order_id}`
                            : 'QRIS dibuat. Silakan cek status.');
                    })
                    .catch(() => showQrisMessage('Gagal membuat QRIS.'));
            };

            qrisPayButton?.addEventListener('click', () => {
                if (!selectedId || paymentDisabled) return;
                const action = qrisPayButton.getAttribute('data-qris-action');
                const isContinue = action === 'continue';
                if (isContinue && qrisPayment?.snap_token) {
                    openSnap(qrisPayment.snap_token);
                    return;
                }
                requestQris();
            });

            paymentTabs.forEach((button) => {
                button.addEventListener('click', () => setPaymentTab(button.dataset.paymentTab));
            });
        })();
    </script>
</x-kasir-pos-layout>
