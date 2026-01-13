<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-slate-800">Kasir</h2>
            <div class="text-xs text-slate-500">POS transaksi</div>
        </div>
    </x-slot>

    @php
        $selectedId = $selected?->id_transaksi;
        $invoiceUrl = $selected ? route('kasir.transaksi.invoice', $selected) : null;
        $statusLabel = $selected?->status_pembayaran ?? null;
        $qrisStatus = $qrisPayment['status_pembayaran'] ?? null;
        $qrisHasPayment = ! empty($qrisPayment);
        $qrisIsUnpaid = $qrisStatus === 'unpaid';
        $qrisIsFailed = in_array($qrisStatus, ['expired', 'failed'], true);
    @endphp

    <div class="min-h-[calc(100vh-120px)] bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="grid gap-6 lg:grid-cols-[300px_1fr_360px]">
            <aside class="space-y-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-slate-800">Kunjungan siap kasir</h3>
                        <span class="text-xs text-slate-500">{{ $rmeVisits->count() }} kunjungan</span>
                    </div>
                    <div class="mt-4 max-h-[360px] space-y-3 overflow-y-auto pr-1">
                        @forelse ($rmeVisits as $rme)
                            @php
                                $pasienLabel = $rme->pasien?->no_rm ?? $rme->id_pasien ?? '-';
                                $dokterLabel = $rme->dokter?->nama_dokter ?? $rme->id_dokter ?? '-';
                            @endphp
                            <div class="rounded-xl border border-slate-200 bg-white px-3 py-3">
                                <div class="text-xs text-slate-500">RME {{ $rme->id_rme }}</div>
                                <div class="mt-1 text-sm font-semibold text-slate-800">{{ $pasienLabel }}</div>
                                <div class="mt-1 text-xs text-slate-500">Dokter: {{ $dokterLabel }}</div>
                                <div class="mt-1 text-xs text-slate-500">Kunjungan: {{ optional($rme->tgl_kunjungan)->format('d-m-Y') }}</div>
                                <form method="POST" action="{{ route('kasir.pos.transaksi.create') }}" class="mt-3">
                                    @csrf
                                    <input type="hidden" name="id_rme" value="{{ $rme->id_rme }}" />
                                    <button
                                        type="submit"
                                        class="inline-flex w-full items-center justify-center rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white hover:bg-teal-700"
                                    >
                                        Pilih
                                    </button>
                                </form>
                            </div>
                        @empty
                            <div class="rounded-lg border border-dashed border-slate-200 px-3 py-6 text-center text-xs text-slate-500">
                                Belum ada RME final.
                            </div>
                        @endforelse
                    </div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-slate-800">Transaksi</h3>
                        <span class="text-xs text-slate-500">{{ $transactions->count() }} daftar</span>
                    </div>
                    <div class="mt-4 max-h-[360px] space-y-3 overflow-y-auto pr-1">
                        @forelse ($transactions as $trx)
                            @php
                                $isActive = $selectedId === $trx->id_transaksi;
                                $amount = $trx->total ?? $trx->subtotal ?? 0;
                                $kasirName = $trx->kasir?->user?->name ?? $trx->kasir?->id_kasir ?? '-';
                            @endphp
                            <form method="POST" action="{{ route('kasir.pos.transaksi.select', $trx->id_transaksi) }}">
                                @csrf
                                <button
                                    type="submit"
                                    class="w-full rounded-xl border px-3 py-3 text-left transition-all {{ $isActive ? 'border-teal-500 bg-teal-50 shadow-sm' : 'border-slate-200 bg-white hover:border-slate-300 hover:shadow-sm' }}"
                                >
                                    <div class="flex items-start justify-between gap-2">
                                        <div>
                                            <div class="text-xs text-slate-500">#{{ $trx->no_transaksi ?? $trx->id_transaksi }}</div>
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
                </div>

                <form method="POST" action="{{ route('kasir.pos.transaksi.create') }}">
                    @csrf
                    <button
                        type="submit"
                        class="flex w-full items-center justify-center rounded-xl bg-slate-900 px-4 py-3 text-sm font-semibold text-white shadow-sm hover:bg-slate-800"
                    >
                        + Penjualan
                    </button>
                </form>
            </aside>

            <section class="space-y-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-800">Keranjang</h3>
                            <p class="text-xs text-slate-500">Kelola item transaksi kasir.</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                data-open-eresep
                                class="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-teal-700 hover:border-teal-200 disabled:cursor-not-allowed disabled:opacity-60"
                                @if (! $selected || $isLocked) disabled @endif
                            >
                                Ambil dari e-Resep
                            </button>
                            <button
                                type="button"
                                data-open-product
                                class="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-4 py-2 text-sm text-slate-600 hover:border-slate-300 disabled:cursor-not-allowed disabled:opacity-60"
                                @if (! $selected || $isLocked) disabled @endif
                            >
                                <span class="text-slate-500">Cari barang (Shift + Space)</span>
                            </button>
                        </div>
                    </div>

                    @if ($selected && $isLocked)
                        <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800">
                            {{ $lockMessage }}
                        </div>
                    @endif

                    @if (! $selected)
                        <div class="mt-6 rounded-lg border border-dashed border-slate-200 px-6 py-10 text-center text-sm text-slate-500">
                            Pilih transaksi di sisi kiri atau pilih RME untuk mulai.
                        </div>
                    @else
                        <div class="mt-6 overflow-x-auto">
                            <table class="min-w-full divide-y divide-slate-200">
                                <thead class="bg-slate-50">
                                    <tr>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Barang</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Harga @</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Jumlah</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Satuan</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Diskon</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Subtotal</th>
                                        <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 bg-white">
                                    @forelse ($cartItems as $detail)
                                        <tr class="hover:bg-slate-50">
                                            <td class="px-4 py-3">
                                                <div class="flex items-center gap-2 text-sm font-semibold text-slate-800">
                                                    <span>{{ $detail->nama_item_snapshot ?? $detail->item?->nama_item ?? '-' }}</span>
                                                    @if ($detail->source === 'eresep')
                                                        <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-semibold text-emerald-700">e-Resep</span>
                                                    @endif
                                                </div>
                                                <div class="text-xs text-slate-500">ID: {{ $detail->id_item ?? '-' }}</div>
                                            </td>
                                            <td class="px-4 py-3 text-sm text-slate-700">
                                                Rp {{ number_format($detail->harga_satuan ?? 0, 0, ',', '.') }}
                                            </td>
                                            <td class="px-4 py-3">
                                                <form
                                                    method="POST"
                                                    action="{{ route('kasir.pos.items.qty', [$selected->id_transaksi, $detail->id_detail]) }}"
                                                    class="flex items-center gap-2"
                                                >
                                                    @csrf
                                                    <input
                                                        type="number"
                                                        name="qty"
                                                        min="1"
                                                        value="{{ $detail->qty }}"
                                                        class="w-20 rounded-lg border border-slate-200 px-2 py-1 text-sm focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200"
                                                        @if ($isLocked) disabled @endif
                                                    />
                                                    <button
                                                        type="submit"
                                                        class="text-xs font-semibold text-slate-600 hover:text-slate-900"
                                                        @if ($isLocked) disabled @endif
                                                    >
                                                        Update
                                                    </button>
                                                </form>
                                            </td>
                                            <td class="px-4 py-3 text-sm text-slate-700">{{ $detail->satuan_snapshot ?? '-' }}</td>
                                            <td class="px-4 py-3 text-sm text-slate-500">-</td>
                                            <td class="px-4 py-3 text-sm font-semibold text-slate-800">
                                                Rp {{ number_format($detail->subtotal ?? 0, 0, ',', '.') }}
                                            </td>
                                            <td class="px-4 py-3 text-right">
                                                <form
                                                    method="POST"
                                                    action="{{ route('kasir.pos.items.remove', [$selected->id_transaksi, $detail->id_detail]) }}"
                                                >
                                                    @csrf
                                                    <button
                                                        type="submit"
                                                        class="inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1 text-xs font-semibold text-red-700 hover:bg-red-100"
                                                        @if (($isLocked && ($statusLabel ?? 'unpaid') !== 'unpaid') || ($isLocked && ($statusLabel ?? 'unpaid') === 'unpaid' && $detail->source === 'eresep')) disabled @endif
                                                    >
                                                        Hapus
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td class="px-4 py-8 text-center text-sm text-slate-500" colspan="7">
                                                Belum ada barang di keranjang.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </section>

            <section class="space-y-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-800">Ringkasan</h3>
                            <p class="text-xs text-slate-500">Total transaksi saat ini.</p>
                        </div>
                        <button
                            type="button"
                            data-open-payment
                            class="inline-flex items-center gap-2 rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                            @if (! $selected || $paymentDisabled) disabled @endif
                        >
                            Bayar <span class="text-xs font-normal opacity-80">(Ctrl + Enter)</span>
                        </button>
                    </div>
                    <div class="mt-4 space-y-3">
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3">
                            <div class="text-xs text-slate-500">Subtotal</div>
                            <div class="mt-1 text-lg font-semibold text-slate-800">Rp {{ number_format($summary['subtotal'], 0, ',', '.') }}</div>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3">
                            <div class="text-xs text-slate-500">Diskon</div>
                            <div class="mt-1 text-lg font-semibold text-slate-800">Rp {{ number_format($summary['diskon'], 0, ',', '.') }}</div>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-white px-4 py-3 shadow-sm">
                            <div class="text-xs text-slate-500">Total</div>
                            <div class="mt-1 text-2xl font-bold text-slate-900">Rp {{ number_format($summary['total'], 0, ',', '.') }}</div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </div>

    <div
        id="drawer-overlay"
        class="fixed inset-0 z-40 hidden bg-slate-900/30 backdrop-blur-sm"
        data-overlay
    ></div>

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
                    <button type="button" data-close-drawer class="rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-600 hover:bg-slate-50">
                        Tutup
                    </button>
                </div>
            </div>

            <div class="flex-1 overflow-y-auto">
                <div id="drawer-products" class="hidden p-5">
                    <div class="flex items-center gap-2">
                        <input
                            id="product-search-input"
                            type="text"
                            placeholder="Cari barang..."
                            class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200"
                        />
                        <button
                            type="button"
                            id="product-search-button"
                            class="rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white hover:bg-teal-700"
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
                            Ketik kata kunci untuk mencari barang.
                        </div>
                    </div>
                </div>

                <div id="drawer-eresep" class="hidden p-5">
                    <div class="flex items-center gap-2">
                        <input
                            id="eresep-search-input"
                            type="text"
                            placeholder="Cari e-Resep atau pasien..."
                            class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200"
                        />
                        <button
                            type="button"
                            id="eresep-search-button"
                            class="rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white hover:bg-teal-700"
                        >
                            Cari
                        </button>
                    </div>

                    <div class="mt-4 space-y-3" id="eresep-results">
                        <div class="rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500">
                            Ketik kata kunci untuk mencari e-Resep final.
                        </div>
                    </div>

                    <div id="eresep-items" class="mt-5 hidden">
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-3 text-xs text-slate-600">
                            <div class="font-semibold text-slate-800" id="eresep-selected-label">e-Resep terpilih</div>
                            <button type="button" id="eresep-change-button" class="mt-2 text-xs font-semibold text-teal-700">Pilih e-Resep lain</button>
                        </div>

                        <div class="mt-4 space-y-2" id="eresep-item-list"></div>

                        <div id="eresep-message" class="mt-3 hidden rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"></div>

                        <button
                            type="button"
                            id="eresep-attach-button"
                            class="mt-4 w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                            @if (! $selected || $isLocked) disabled @endif
                        >
                            Tambahkan ke Keranjang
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
                            @if (! $selected || $isLocked) disabled @endif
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
                            class="mt-4 w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                            @if (! $selected || $isLocked) disabled @endif
                        >
                            Proses Tunai
                        </button>
                    </div>

                    <div id="payment-qris" class="mt-5 hidden">
                        @if ($paymentDisabled)
                            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-3 text-sm text-emerald-700">
                                Lunas. Pembayaran sudah selesai.
                            </div>
                        @elseif ($qrisHasPayment && $qrisIsUnpaid)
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

                    @if ($invoiceUrl)
                        <a
                            href="{{ $invoiceUrl }}"
                            class="mt-5 inline-flex w-full items-center justify-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            Lihat invoice
                        </a>
                    @endif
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
            const closeButton = document.querySelector('[data-close-drawer]');
            const drawerTitle = document.querySelector('[data-drawer-title]');
            const drawerSubtitle = document.querySelector('[data-drawer-subtitle]');
            const productSection = document.getElementById('drawer-products');
            const eresepSection = document.getElementById('drawer-eresep');
            const paymentSection = document.getElementById('drawer-payment');
            const searchInput = document.getElementById('product-search-input');
            const searchButton = document.getElementById('product-search-button');
            const resultsContainer = document.getElementById('product-results');
            const openEresep = document.querySelector('[data-open-eresep]');
            const eresepSearchInput = document.getElementById('eresep-search-input');
            const eresepSearchButton = document.getElementById('eresep-search-button');
            const eresepResults = document.getElementById('eresep-results');
            const eresepItemsSection = document.getElementById('eresep-items');
            const eresepItemList = document.getElementById('eresep-item-list');
            const eresepSelectedLabel = document.getElementById('eresep-selected-label');
            const eresepAttachButton = document.getElementById('eresep-attach-button');
            const eresepChangeButton = document.getElementById('eresep-change-button');
            const eresepMessage = document.getElementById('eresep-message');
            const cashAmount = document.getElementById('cash-amount');
            const cashChange = document.getElementById('cash-change');
            const cashPayButton = document.getElementById('cash-pay-button');
            const qrisPayButton = document.getElementById('qris-pay-button');
            const qrisResult = document.getElementById('qris-result');
            const paymentTabs = document.querySelectorAll('[data-payment-tab]');
            const paymentCash = document.getElementById('payment-cash');
            const paymentQris = document.getElementById('payment-qris');
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
            const selectedId = @json($selectedId);
            const totalAmount = @json($summary['total']);
            const qrisPayment = @json($qrisPayment);
            const paymentDisabled = @json($paymentDisabled);
            let selectedEresepId = null;
            let selectedEresepLabel = null;

            const openDrawer = (mode) => {
                if (!drawer || !overlay) {
                    return;
                }
                drawer.classList.remove('hidden');
                overlay.classList.remove('hidden');
                requestAnimationFrame(() => drawer.classList.remove('translate-x-full'));

                if (productSection) productSection.classList.add('hidden');
                if (paymentSection) paymentSection.classList.add('hidden');
                if (eresepSection) eresepSection.classList.add('hidden');

                if (mode === 'payment') {
                    if (drawerTitle) drawerTitle.textContent = 'Pembayaran';
                    if (drawerSubtitle) drawerSubtitle.textContent = 'Pilih metode pembayaran.';
                    paymentSection?.classList.remove('hidden');
                    setPaymentTab('cash');
                } else if (mode === 'eresep') {
                    if (drawerTitle) drawerTitle.textContent = 'Ambil dari e-Resep';
                    if (drawerSubtitle) drawerSubtitle.textContent = 'Pilih resep final untuk ditambahkan.';
                    eresepSection?.classList.remove('hidden');
                    setTimeout(() => eresepSearchInput?.focus(), 50);
                } else {
                    if (drawerTitle) drawerTitle.textContent = 'Cari barang';
                    if (drawerSubtitle) drawerSubtitle.textContent = 'Tambahkan barang ke keranjang.';
                    productSection?.classList.remove('hidden');
                    setTimeout(() => searchInput?.focus(), 50);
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

            openProduct?.addEventListener('click', () => openDrawer('product'));
            openEresep?.addEventListener('click', () => openDrawer('eresep'));
            openPayment?.addEventListener('click', () => openDrawer('payment'));
            closeButton?.addEventListener('click', closeDrawer);
            overlay?.addEventListener('click', closeDrawer);

            document.addEventListener('keydown', (event) => {
                const isInput = ['INPUT', 'TEXTAREA'].includes(event.target.tagName);
                if (event.key === 'Escape') {
                    closeDrawer();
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

            const renderResults = (items) => {
                if (!resultsContainer) {
                    return;
                }
                resultsContainer.innerHTML = '';
                if (!items.length) {
                    const empty = document.createElement('div');
                    empty.className = 'rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500';
                    empty.textContent = 'Tidak ada hasil.';
                    resultsContainer.appendChild(empty);
                    return;
                }

                items.forEach((item) => {
                    const card = document.createElement('div');
                    card.className = 'rounded-xl border border-slate-200 bg-white p-3 shadow-sm';
                    const price = new Intl.NumberFormat('id-ID').format(item.harga_default || 0);
                    const badge = item.is_active ? 'Aktif' : 'Nonaktif';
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
                            <button class="rounded-lg bg-teal-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-700" data-add-item="${item.id_item}">
                                + ${item.satuan || 'item'}
                            </button>
                        </div>
                    `;
                    resultsContainer.appendChild(card);
                });
            };

            const setEresepMessage = (message) => {
                if (!eresepMessage) {
                    return;
                }
                if (!message) {
                    eresepMessage.classList.add('hidden');
                    eresepMessage.textContent = '';
                    return;
                }
                eresepMessage.textContent = message;
                eresepMessage.classList.remove('hidden');
            };

            const renderEresepResults = (items) => {
                if (!eresepResults) {
                    return;
                }
                eresepResults.innerHTML = '';
                if (!items.length) {
                    const empty = document.createElement('div');
                    empty.className = 'rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500';
                    empty.textContent = 'e-Resep final tidak ditemukan.';
                    eresepResults.appendChild(empty);
                    return;
                }

                items.forEach((item) => {
                    const card = document.createElement('div');
                    card.className = 'rounded-xl border border-slate-200 bg-white p-3 shadow-sm';
                    const label = item.label || item.id_eresep;
                    card.innerHTML = `
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="text-sm font-semibold text-slate-800">${label}</div>
                                <div class="mt-1 text-xs text-slate-500">ID e-Resep: ${item.id_eresep}</div>
                            </div>
                            <button class="rounded-lg bg-teal-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-700" data-select-eresep="${item.id_eresep}" data-label="${label}">
                                Pilih
                            </button>
                        </div>
                    `;
                    eresepResults.appendChild(card);
                });
            };

            const renderEresepItems = (items) => {
                if (!eresepItemList || !eresepItemsSection) {
                    return;
                }
                eresepItemList.innerHTML = '';
                setEresepMessage('');

                if (!items.length) {
                    const empty = document.createElement('div');
                    empty.className = 'rounded-lg border border-dashed border-slate-200 px-4 py-6 text-center text-sm text-slate-500';
                    empty.textContent = 'Tidak ada item di e-Resep.';
                    eresepItemList.appendChild(empty);
                    return;
                }

                items.forEach((item) => {
                    const row = document.createElement('label');
                    row.className = 'flex items-start gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm';
                    row.innerHTML = `
                        <input type="checkbox" class="mt-1 h-4 w-4 rounded border-slate-300 text-teal-600" value="${item.id}" data-eresep-item checked />
                        <div>
                            <div class="font-semibold text-slate-800">${item.nama_item || item.id_item}</div>
                            <div class="mt-1 text-xs text-slate-500">Qty resep: ${item.qty} ${item.satuan || ''}</div>
                        </div>
                    `;
                    eresepItemList.appendChild(row);
                });

                if (eresepAttachButton) {
                    const checked = eresepItemList.querySelectorAll('[data-eresep-item]:checked');
                    eresepAttachButton.disabled = checked.length === 0;
                }
            };

            const runSearch = () => {
                const query = searchInput?.value.trim();
                if (!query || !selectedId) {
                    return;
                }
                fetch(`{{ route('kasir.pos.items.search') }}?q=${encodeURIComponent(query)}`)
                    .then((response) => (response.ok ? response.json() : []))
                    .then((data) => renderResults(Array.isArray(data) ? data : []))
                    .catch(() => renderResults([]));
            };

            const runEresepSearch = () => {
                const query = eresepSearchInput?.value.trim();
                if (!query || !selectedId) {
                    return;
                }
                fetch(`{{ route('kasir.pos.eresep.search') }}?q=${encodeURIComponent(query)}`)
                    .then((response) => (response.ok ? response.json() : []))
                    .then((data) => renderEresepResults(Array.isArray(data) ? data : []))
                    .catch(() => renderEresepResults([]));
            };

            searchButton?.addEventListener('click', runSearch);
            searchInput?.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    runSearch();
                }
            });

            eresepSearchButton?.addEventListener('click', runEresepSearch);
            eresepSearchInput?.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    runEresepSearch();
                }
            });

            eresepResults?.addEventListener('click', (event) => {
                const target = event.target.closest('[data-select-eresep]');
                if (!target || !selectedId) {
                    return;
                }
                selectedEresepId = target.getAttribute('data-select-eresep');
                selectedEresepLabel = target.getAttribute('data-label');
                if (eresepSelectedLabel) {
                    eresepSelectedLabel.textContent = selectedEresepLabel || selectedEresepId;
                }
                if (eresepItemsSection) {
                    eresepItemsSection.classList.remove('hidden');
                }
                if (eresepItemList) {
                    eresepItemList.innerHTML = '';
                }
                setEresepMessage('');
                fetch(`{{ route('kasir.pos.eresep.items', '__ID__') }}`.replace('__ID__', selectedEresepId), {
                    headers: { Accept: 'application/json' },
                })
                    .then((response) => (response.ok ? response.json() : []))
                    .then((data) => renderEresepItems(Array.isArray(data) ? data : []))
                    .catch(() => renderEresepItems([]));
            });

            eresepChangeButton?.addEventListener('click', () => {
                selectedEresepId = null;
                selectedEresepLabel = null;
                if (eresepItemsSection) {
                    eresepItemsSection.classList.add('hidden');
                }
                if (eresepItemList) {
                    eresepItemList.innerHTML = '';
                }
                setEresepMessage('');
                setTimeout(() => eresepSearchInput?.focus(), 50);
            });

            resultsContainer?.addEventListener('click', (event) => {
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
                    },
                    body: JSON.stringify({ id_item: itemId }),
                }).then(() => window.location.reload());
            });

            eresepItemList?.addEventListener('change', () => {
                if (!eresepAttachButton) {
                    return;
                }
                const checked = eresepItemList.querySelectorAll('[data-eresep-item]:checked');
                eresepAttachButton.disabled = checked.length === 0;
            });

            eresepAttachButton?.addEventListener('click', () => {
                if (!selectedId || !selectedEresepId || !eresepItemList) {
                    return;
                }
                const selectedItems = Array.from(eresepItemList.querySelectorAll('[data-eresep-item]:checked'))
                    .map((input) => parseInt(input.value, 10))
                    .filter((value) => Number.isInteger(value));

                if (!selectedItems.length) {
                    setEresepMessage('Pilih minimal 1 item e-Resep.');
                    return;
                }

                setEresepMessage('');
                fetch(`{{ route('kasir.pos.eresep.attach', '__ID__') }}`.replace('__ID__', selectedId), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken || '',
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({
                        id_eresep: selectedEresepId,
                        selected_item_ids: selectedItems,
                    }),
                })
                    .then(async (response) => {
                        const payload = await response.json().catch(() => ({}));
                        if (response.ok && payload.success) {
                            window.location.reload();
                            return;
                        }
                        setEresepMessage(payload.message || 'Gagal menambahkan e-Resep.');
                    })
                    .catch(() => setEresepMessage('Gagal menambahkan e-Resep.'));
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
                }).then(() => window.location.reload());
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
                    onSuccess: () => window.location.reload(),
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
                if (isContinue && qrisPayment?.status_pembayaran === 'unpaid' && qrisPayment?.snap_token) {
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
</x-app-layout>
