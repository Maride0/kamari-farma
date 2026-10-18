<div data-honor-reconciliation>
    <p class="text-sm text-slate-600">Pengakuan honor mengikuti tanggal jurnal pembayaran pasien. Nilai jasa konsultasi adalah nilai bruto sebelum alokasi diskon.</p>
    <div class="mt-3 overflow-x-auto rounded-lg border border-slate-200">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-left text-xs text-slate-600">
                <tr>
                    <th class="px-3 py-3">Tanggal Pengakuan Honor</th>
                    <th class="px-3 py-3">No. Transaksi</th>
                    <th class="px-3 py-3">Pasien</th>
                    <th class="px-3 py-3">No. RM</th>
                    <th class="px-3 py-3 text-right">Nilai Jasa Konsultasi</th>
                    <th class="px-3 py-3 text-right">Honor Dokter</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($card['rows'] as $detail)
                    <tr data-honor-payment="{{ $detail->id_pembayaran }}">
                        <td class="px-3 py-3">{{ \Carbon\Carbon::parse($detail->recognition_date)->format('d/m/Y') }}</td>
                        <td class="px-3 py-3">{{ $detail->no_transaksi ?: $detail->id_transaksi }}</td>
                        <td class="px-3 py-3">{{ $detail->nama_pasien ?: '-' }}</td>
                        <td class="px-3 py-3">{{ $detail->no_rm ?: '-' }}</td>
                        <td class="px-3 py-3 text-right">Rp {{ number_format($detail->consultation_gross, 0, ',', '.') }}</td>
                        <td class="px-3 py-3 text-right">Rp {{ number_format($detail->honor, 0, ',', '.') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-3 py-5 text-center text-slate-500">Tidak ada pengakuan honor pada periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <dl class="mt-4 grid gap-2 rounded-lg bg-slate-50 p-4 text-sm">
        <div class="flex justify-between gap-4"><dt>Jumlah transaksi honor</dt><dd>{{ $card['event_count'] }}</dd></div>
        <div class="flex justify-between gap-4"><dt>Total Nilai Jasa Konsultasi</dt><dd>Rp {{ number_format($card['consultation_gross'], 0, ',', '.') }}</dd></div>
        <div class="flex justify-between gap-4"><dt>Honor Timbul</dt><dd>Rp {{ number_format($card['honor_timbul'], 0, ',', '.') }}</dd></div>
        <div class="flex justify-between gap-4"><dt>Honor Sudah Dibayar</dt><dd>Rp {{ number_format($card['honor_dibayar'], 0, ',', '.') }}</dd></div>
        <div class="flex justify-between gap-4 font-semibold"><dt>Sisa Utang Honor</dt><dd>Rp {{ number_format($card['sisa_honor'], 0, ',', '.') }}</dd></div>
    </dl>
    @if ($card['settlement_block_reason'])
        <p class="mt-3 text-sm text-amber-800">{{ $card['settlement_block_reason'] }}</p>
    @endif
    @if ($card['sisa_honor'] <= 0)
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
                            <td class="p-2">{{ $settlement->paid_at?->format('d/m/Y H:i') }}</td>
                            <td class="p-2 text-right">Rp {{ number_format($settlement->total_amount, 0, ',', '.') }}</td>
                            <td class="p-2">{{ $settlement->payment_source === 'cash' ? 'Kas' : 'Bank' }}</td>
                            <td class="p-2"><a class="text-blue-700 underline" href="{{ route('admin.laporan.jasa-dokter.settlement.cetak', $settlement) }}" target="_blank" rel="noopener">Cetak Bukti Honor</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
