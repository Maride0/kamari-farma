<div data-honor-reconciliation>
    <p class="text-sm text-slate-600">Pengakuan honor mengikuti tanggal jurnal pembayaran pasien. Nilai jasa konsultasi adalah nilai bruto sebelum alokasi diskon.</p>
    <div class="mt-3 overflow-x-auto rounded-lg border border-slate-200" tabindex="0" role="region" aria-label="Rincian transaksi honor dokter">
        <table class="min-w-full divide-y divide-slate-200 text-sm" data-honor-detail-table>
            <thead class="bg-slate-50 text-left text-xs text-slate-600">
                <tr>
                    <th class="px-3 py-3">Tanggal Pengakuan Honor</th>
                    <th class="px-3 py-3">No. Transaksi</th>
                    <th class="px-3 py-3">Pasien</th>
                    <th class="px-3 py-3">No. RM</th>
                    <th class="px-3 py-3 text-right">Nilai Jasa Konsultasi</th>
                    <th class="px-3 py-3 text-right">Honor Dokter</th>
                    <th class="px-3 py-3 text-left">Status Honor</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($card['rows'] as $detail)
                    <tr data-honor-payment="{{ $detail->id_pembayaran }}" data-honor-status="{{ $detail->honor_status }}">
                        <td class="px-3 py-3">{{ \Carbon\Carbon::parse($detail->recognition_date)->format('d/m/Y') }}</td>
                        <td class="px-3 py-3">{{ $detail->no_transaksi ?: $detail->id_transaksi }}</td>
                        <td class="px-3 py-3">{{ $detail->nama_pasien ?: '-' }}</td>
                        <td class="px-3 py-3">{{ $detail->no_rm ?: '-' }}</td>
                        <td class="whitespace-nowrap px-3 py-3 text-right">Rp {{ number_format($detail->consultation_gross, 0, ',', '.') }}</td>
                        <td class="whitespace-nowrap px-3 py-3 text-right">Rp {{ number_format($detail->honor, 0, ',', '.') }}</td>
                        <td class="px-3 py-3 text-left">
                            @if ($detail->honor_status === 'paid')
                                <span class="inline-flex whitespace-nowrap rounded-full bg-emerald-50 px-2 py-1 text-xs font-medium text-emerald-700">Lunas</span>
                                <span class="mt-1 block whitespace-nowrap text-xs text-slate-500" data-honor-paid-at>{{ \Carbon\CarbonImmutable::parse($detail->honor_paid_at, 'Asia/Jakarta')->format('d/m/Y') }}</span>
                            @elseif ($detail->honor_status === 'outstanding')
                                <span class="inline-flex whitespace-nowrap rounded-full bg-amber-50 px-2 py-1 text-xs font-medium text-amber-800">Belum Lunas</span>
                            @else
                                <span class="inline-flex rounded-full bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">Perlu Rekonsiliasi</span>
                                <span class="mt-1 block min-w-[160px] text-xs text-slate-500">{{ $detail->honor_status_note }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-3 py-5 text-center text-slate-500">Tidak ada pengakuan honor pada periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <dl class="mt-4 grid gap-2 rounded-lg bg-slate-50 p-4 text-sm">
        <div class="flex flex-wrap justify-between gap-2"><dt>Jumlah transaksi honor</dt><dd>{{ $card['event_count'] }}</dd></div>
        <div class="flex flex-wrap justify-between gap-2"><dt>Total Nilai Jasa Konsultasi</dt><dd>Rp {{ number_format($card['consultation_gross'], 0, ',', '.') }}</dd></div>
        <div class="flex flex-wrap justify-between gap-2 font-semibold" data-honor-total><dt>Total Honor Dokter</dt><dd>Rp {{ number_format($card['honor_timbul'], 0, ',', '.') }}</dd></div>
        <div class="flex flex-wrap justify-between gap-2" data-honor-paid-total><dt>Honor Lunas</dt><dd>Rp {{ number_format($card['honor_lunas'], 0, ',', '.') }}</dd></div>
        <div class="flex flex-wrap justify-between gap-2" data-honor-outstanding-total><dt>Honor Belum Lunas</dt><dd>Rp {{ number_format($card['honor_belum_lunas'], 0, ',', '.') }}</dd></div>
        @if ($card['honor_unverified'] !== 0)
            <div class="flex flex-wrap justify-between gap-2" data-honor-unverified-total><dt>Honor Perlu Rekonsiliasi</dt><dd>Rp {{ number_format($card['honor_unverified'], 0, ',', '.') }}</dd></div>
        @endif
    </dl>
    @if (! $card['status_totals_reconcile'])
        <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status" data-honor-reconciliation-warning>Rincian belum dapat direkonsiliasi dengan total laporan. Honor Dibayar pada laporan: Rp {{ number_format($card['honor_dibayar'], 0, ',', '.') }}; Sisa Utang Honor: Rp {{ number_format($card['sisa_honor'], 0, ',', '.') }}. Tidak ada status historis yang diasumsikan.</p>
    @elseif ($card['status_review_count'] > 0)
        <p class="mt-3 text-sm text-slate-600" role="status">Total honor sesuai laporan, tetapi bukti pelunasan beberapa transaksi belum mencakup seluruh jurnal honornya.</p>
    @endif
    @if ($card['settlement_block_reason'])
        <p class="mt-3 text-sm text-amber-800">{{ $card['settlement_block_reason'] }}</p>
    @endif
    @if ($card['sisa_honor'] <= 0 && $card['status_totals_reconcile'])
        <p class="mt-3 text-sm text-emerald-700">Tidak ada sisa utang honor yang perlu dibayar pada periode ini.</p>
    @endif
    @if ($card['settlement_block_reason'])
        <p class="mt-3 text-sm text-slate-600">Pembayaran honor historis tetap tercantum pada total laporan, tetapi tidak memiliki bukti rincian per transaksi.</p>
    @endif
    @if ($card['settlements']->isNotEmpty())
        <h3 class="mt-5 font-semibold">Riwayat Pembayaran Honor</h3>
        <div class="mt-2 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead><tr><th class="p-2 text-left">Referensi</th><th class="p-2 text-left">Tanggal Bayar</th><th class="p-2 text-right">Total</th><th class="p-2">Sumber</th><th class="p-2">Bukti</th></tr></thead>
                <tbody>
                    @foreach ($card['settlements'] as $settlement)
                        <tr>
                            <td class="p-2">{{ $settlement->settlement_reference }}</td>
                            <td class="p-2">{{ $settlement->status_verified ? $settlement->paid_at?->format('d/m/Y H:i') : 'Perlu Rekonsiliasi' }}</td>
                            <td class="p-2 text-right">Rp {{ number_format($settlement->total_amount, 0, ',', '.') }}</td>
                            <td class="p-2">{{ $settlement->payment_source === 'cash' ? 'Kas' : 'Bank' }}</td>
                            <td class="p-2">
                                @if ($settlement->status_verified)
                                    <a class="text-blue-700 underline" href="{{ route('admin.laporan.jasa-dokter.settlement.cetak', $settlement) }}" target="_blank" rel="noopener">Cetak Bukti Honor</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
