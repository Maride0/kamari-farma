<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Riwayat Kasir</h2>
                <p class="text-xs text-slate-500">Daftar transaksi kasir untuk review dan cetak invoice.</p>
            </div>
        </div>
    </x-slot>

    @php
        $expandFrom = now()->subDays(30)->toDateString();
        $expandTo = now()->toDateString();
    @endphp

    <div class="min-h-[calc(100vh-120px)] bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            @if (session('error'))
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                    {{ session('error') }}
                    <a href="{{ route('kasir.riwayat.index', request()->query()) }}" class="ml-2 font-semibold text-rose-700 underline">Coba lagi</a>
                </div>
            @endif

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" action="{{ route('kasir.riwayat.index') }}" class="flex flex-wrap items-end gap-3">
                    <div class="flex-1 min-w-[200px]">
                        <label class="text-sm font-semibold text-slate-700">Cari transaksi</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $filters['q'] ?? '' }}"
                            placeholder="No transaksi, nama, telp, atau ref QRIS"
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
                            <option value="qris" @selected(($filters['method'] ?? '') === 'qris')>QRIS</option>
                            <option value="cash" @selected(($filters['method'] ?? '') === 'cash')>Cash</option>
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Urutkan</label>
                        <select
                            name="sort"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="newest" @selected(($filters['sort'] ?? '') === 'newest')>Terbaru</option>
                            <option value="oldest" @selected(($filters['sort'] ?? '') === 'oldest')>Terlama</option>
                        </select>
                    </div>
                    <button
                        type="submit"
                        class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        Terapkan
                    </button>
                    <a
                        href="{{ route('kasir.riwayat.index') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="hidden overflow-x-auto md:block">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">
                                    <input
                                        type="checkbox"
                                        id="select-all"
                                        class="h-4 w-4 rounded border-slate-300 text-slate-900 focus:ring-slate-500"
                                    />
                                </th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Waktu</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">No Transaksi</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Customer</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Total</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Metode</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            @forelse ($transactions as $trx)
                                @php
                                    $latestPayment = $trx->pembayarans->first();
                                    $method = $latestPayment?->metode_pembayaran;
                                    $methodLabel = $method === 'qris' ? 'QRIS' : ($method === 'cash' ? 'Cash' : '-');
                                    $status = $latestPayment?->status_pembayaran;
                                    $statusLabel = $status ? strtoupper($status) : 'DRAFT';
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
                                    $rowStatus = $status ?? 'draft';
                                    $isDeletable = in_array($rowStatus, $deleteAllowedStatuses ?? [], true)
                                        && ! in_array($rowStatus, $settledStatuses ?? [], true)
                                        && ($trx->status_pembayaran ?? 'unpaid') === 'unpaid'
                                        && $trx->finalized_at === null
                                        && ! ($trx->is_revenue_posted ?? false);
                                    $amount = $trx->total ?? $trx->subtotal ?? 0;
                                    $customerName = $trx->pasien?->nama_pasien ?? $trx->pasien?->no_rm ?? $trx->pasien?->id_pasien ?? '-';
                                    $customerPhone = $trx->pasien?->no_telp;
                                    $invoiceNumber = $trx->invoiceNumber();
                                    $displayNumber = $invoiceNumber ?: ($trx->no_transaksi ?? $trx->id_transaksi);
                                @endphp
                                <tr class="cursor-pointer hover:bg-slate-50" data-row-link data-href="{{ route('kasir.riwayat.show', $trx->id_transaksi) }}">
                                    <td class="px-4 py-3">
                                        @if ($isDeletable)
                                            <input
                                                type="checkbox"
                                                class="row-checkbox h-4 w-4 rounded border-slate-300 text-rose-600 focus:ring-rose-500"
                                                value="{{ $trx->id_transaksi }}"
                                            />
                                        @else
                                            <span class="inline-block h-4 w-4"></span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-sm text-slate-700">
                                        <div class="font-medium text-slate-800">{{ optional($trx->created_at)->format('d-m-Y H:i') }}</div>
                                        <div class="text-xs text-slate-500">{{ optional($trx->tgl_transaksi)->format('d-m-Y') }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-sm font-semibold text-slate-800">{{ $displayNumber }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">
                                        <div class="font-medium text-slate-800">{{ $customerName }}</div>
                                        <div class="text-xs text-slate-500">{{ $customerPhone ?? '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-sm font-semibold text-slate-800">Rp {{ number_format($amount, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-600">
                                            {{ $methodLabel }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold {{ $badgeClass }}">{{ $badgeLabel }}</span>
                                        @if ($statusLabel !== 'DRAFT')
                                            <div class="mt-1 text-[10px] text-slate-500">{{ $statusLabel }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <a
                                            href="{{ route('kasir.transaksi.invoice', $trx->id_transaksi) }}"
                                            class="inline-flex items-center rounded-lg bg-slate-900 px-3 py-1 text-xs font-semibold text-white hover:bg-slate-800"
                                            onclick="event.stopPropagation()"
                                        >
                                            Cetak Invoice
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="px-4 py-8 text-center text-sm text-slate-500">
                                        Belum ada transaksi pada rentang tanggal ini.
                                        <div class="mt-3">
                                            <a
                                                href="{{ route('kasir.riwayat.index', array_merge(request()->query(), ['from' => $expandFrom, 'to' => $expandTo])) }}"
                                                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                            >
                                                Perluas tanggal
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="divide-y divide-slate-100 md:hidden">
                    @forelse ($transactions as $trx)
                        @php
                            $latestPayment = $trx->pembayarans->first();
                            $method = $latestPayment?->metode_pembayaran;
                            $methodLabel = $method === 'qris' ? 'QRIS' : ($method === 'cash' ? 'Cash' : '-');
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
                            $amount = $trx->total ?? $trx->subtotal ?? 0;
                            $customerName = $trx->pasien?->nama_pasien ?? $trx->pasien?->no_rm ?? $trx->pasien?->id_pasien ?? '-';
                            $invoiceNumber = $trx->invoiceNumber();
                            $displayNumber = $invoiceNumber ?: ($trx->no_transaksi ?? $trx->id_transaksi);
                        @endphp
                        <div class="space-y-3 p-4 cursor-pointer hover:bg-slate-50" data-row-link data-href="{{ route('kasir.riwayat.show', $trx->id_transaksi) }}">
                            <div class="flex items-start justify-between">
                                <div>
                                    <p class="text-xs text-slate-500">{{ optional($trx->created_at)->format('d-m-Y H:i') }}</p>
                                    <p class="text-sm font-semibold text-slate-800">{{ $displayNumber }}</p>
                                    <p class="text-xs text-slate-500">{{ $customerName }}</p>
                                </div>
                                <div class="text-right">
                                    <p class="text-sm font-semibold text-slate-800">Rp {{ number_format($amount, 0, ',', '.') }}</p>
                                    <p class="text-xs text-slate-500">{{ optional($trx->tgl_transaksi)->format('d-m-Y') }}</p>
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-600">
                                    {{ $methodLabel }}
                                </span>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold {{ $badgeClass }}">{{ $badgeLabel }}</span>
                            </div>
                            @php
                                $rowStatus = $status ?? 'draft';
                                $isDeletable = in_array($rowStatus, $deleteAllowedStatuses ?? [], true)
                                    && ! in_array($rowStatus, $settledStatuses ?? [], true)
                                    && ($trx->status_pembayaran ?? 'unpaid') === 'unpaid'
                                    && $trx->finalized_at === null
                                    && ! ($trx->is_revenue_posted ?? false);
                            @endphp
                            <div class="flex items-center gap-2">
                                @if ($isDeletable)
                                    <label class="inline-flex items-center gap-2 text-xs font-semibold text-rose-600">
                                        <input
                                            type="checkbox"
                                            class="row-checkbox h-4 w-4 rounded border-slate-300 text-rose-600 focus:ring-rose-500"
                                            value="{{ $trx->id_transaksi }}"
                                        />
                                        Pilih
                                    </label>
                                @endif
                                <a
                                    href="{{ route('kasir.transaksi.invoice', $trx->id_transaksi) }}"
                                    class="inline-flex flex-1 items-center justify-center rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                                    onclick="event.stopPropagation()"
                                >
                                    Cetak Invoice
                                </a>
                            </div>
                    </div>
                @empty
                        <div class="p-6 text-center text-sm text-slate-500">
                            Belum ada transaksi pada rentang tanggal ini.
                            <div class="mt-3">
                                <a
                                    href="{{ route('kasir.riwayat.index', array_merge(request()->query(), ['from' => $expandFrom, 'to' => $expandTo])) }}"
                                    class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                >
                                    Perluas tanggal
                                </a>
                            </div>
                        </div>
                    @endforelse
                </div>

                <div class="border-t border-slate-200 px-4 py-3">
                    {{ $transactions->links() }}
                </div>
            </div>
        </div>
    </div>
</x-app-layout>

<div id="bulk-bar" class="fixed inset-x-0 bottom-4 z-40 hidden px-4">
    <div class="mx-auto flex max-w-4xl items-center justify-between rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm shadow-lg">
        <div class="text-slate-700">
            <span id="bulk-count" class="font-semibold">0</span> transaksi dipilih
        </div>
        <div class="flex items-center gap-2">
            <button
                type="button"
                id="bulk-cancel"
                class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
            >
                Batal
            </button>
            <button
                type="button"
                id="bulk-delete"
                class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700"
            >
                Hapus (0)
            </button>
        </div>
    </div>
</div>

<div id="bulk-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true">
    <div class="w-full max-w-sm rounded-xl bg-white p-5 shadow-xl">
        <div class="text-sm font-semibold text-slate-800">Konfirmasi Hapus</div>
        <div class="mt-2 text-sm text-slate-600">
            Transaksi yang dihapus tidak dapat dikembalikan.
        </div>
        <div class="mt-2 text-xs text-rose-600">Transaksi LUNAS tidak dapat dihapus.</div>
        <div class="mt-5 flex items-center justify-end gap-2">
            <button
                type="button"
                id="bulk-close"
                class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50"
            >
                Batal
            </button>
            <button
                type="button"
                id="bulk-confirm"
                class="rounded-lg bg-rose-600 px-3 py-2 text-xs font-semibold text-white hover:bg-rose-700"
            >
                Hapus
            </button>
        </div>
    </div>
</div>

<script>
    (function () {
        const selectAll = document.getElementById('select-all');
        const rowCheckboxes = Array.from(document.querySelectorAll('.row-checkbox'));
        const bulkBar = document.getElementById('bulk-bar');
        const bulkCount = document.getElementById('bulk-count');
        const bulkDelete = document.getElementById('bulk-delete');
        const bulkCancel = document.getElementById('bulk-cancel');
        const bulkModal = document.getElementById('bulk-modal');
        const bulkClose = document.getElementById('bulk-close');
        const bulkConfirm = document.getElementById('bulk-confirm');
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

        const getSelected = () => rowCheckboxes.filter((cb) => cb.checked).map((cb) => cb.value);

        const updateBulkBar = () => {
            const selected = getSelected();
            if (bulkCount) bulkCount.textContent = String(selected.length);
            if (bulkDelete) bulkDelete.textContent = `Hapus (${selected.length})`;
            if (bulkBar) bulkBar.classList.toggle('hidden', selected.length === 0);
            if (selectAll) {
                const selectable = rowCheckboxes.length;
                selectAll.checked = selectable > 0 && selected.length === selectable;
                selectAll.indeterminate = selected.length > 0 && selected.length < selectable;
            }
        };

        selectAll?.addEventListener('change', () => {
            rowCheckboxes.forEach((cb) => {
                cb.checked = selectAll.checked;
            });
            updateBulkBar();
        });

        rowCheckboxes.forEach((cb) => {
            cb.addEventListener('change', updateBulkBar);
        });

        bulkCancel?.addEventListener('click', () => {
            rowCheckboxes.forEach((cb) => {
                cb.checked = false;
            });
            if (selectAll) {
                selectAll.checked = false;
                selectAll.indeterminate = false;
            }
            updateBulkBar();
        });

        bulkDelete?.addEventListener('click', () => {
            if (bulkModal) {
                bulkModal.classList.remove('hidden');
                bulkModal.classList.add('flex');
            }
        });

        bulkClose?.addEventListener('click', () => {
            if (bulkModal) {
                bulkModal.classList.add('hidden');
                bulkModal.classList.remove('flex');
            }
        });

        bulkModal?.addEventListener('click', (event) => {
            if (event.target === bulkModal) {
                bulkModal.classList.add('hidden');
                bulkModal.classList.remove('flex');
            }
        });

        bulkConfirm?.addEventListener('click', () => {
            const selected = getSelected();
            if (!selected.length) {
                return;
            }
            fetch(`{{ route('kasir.riwayat.bulk-delete') }}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken || '',
                    Accept: 'application/json',
                },
                body: JSON.stringify({ ids: selected }),
            }).then(async (response) => {
                if (response.ok) {
                    window.location.reload();
                    return;
                }
                const payload = await response.json().catch(() => ({}));
                alert(payload.message || 'Gagal menghapus transaksi.');
            });
        });

        updateBulkBar();
    })();
</script>

<script>
    document.querySelectorAll('[data-row-link]').forEach((row) => {
        row.addEventListener('click', (event) => {
            const target = event.target;
            if (target.closest('a, button, input, label')) {
                return;
            }
            const href = row.getAttribute('data-href');
            if (href) {
                window.location.href = href;
            }
        });
    });
</script>
