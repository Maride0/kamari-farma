<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Faktur Penjualan</title>
    <style>
        :root { --text:#172033; --muted:#64748b; --line:#e2e8f0; --soft:#f8fafc; --accent:#0f766e; }
        * { box-sizing:border-box; }
        body { margin:0; padding:24px; color:var(--text); background:#fff; font-family:"Helvetica Neue",Arial,sans-serif; font-size:13px; }
        .document { max-width:900px; margin:0 auto; }
        .actions { max-width:900px; margin:0 auto 16px; }
        .actions button { border:0; border-radius:7px; padding:8px 14px; color:#fff; background:var(--accent); cursor:pointer; }
        .header { display:grid; grid-template-columns:minmax(0,1fr) minmax(300px,1fr); align-items:start; gap:32px; padding-bottom:18px; border-bottom:2px solid var(--text); }
        .header-brand { min-width:0; }
        .title { margin:0 0 10px; color:var(--text); font-size:25px; font-weight:750; letter-spacing:.02em; }
        .pharmacy { font-size:15px; font-weight:700; }
        .pharmacy-detail { margin-top:3px; color:var(--muted); line-height:1.45; }
        .header-meta { width:auto; padding-top:0; }
        .meta-row { display:grid; grid-template-columns:112px 1fr; gap:12px; padding:3px 0; line-height:1.5; }
        .meta-label { color:var(--muted); }
        .meta-value { font-weight:600; text-align:right; }
        .status { color:#0f766e; }
        .section { margin-top:20px; }
        .recipient { padding:2px 0; line-height:1.55; }
        .recipient-label { display:block; color:var(--muted); font-size:12px; font-weight:600; }
        .recipient-name { font-size:14px; font-weight:650; }
        .cashier-meta { margin-top:12px; color:var(--muted); font-size:12px; }
        .service-detail { display:block; margin-top:3px; color:var(--muted); font-size:12px; line-height:1.4; }
        .muted { color:var(--muted); }
        table { width:100%; border-collapse:collapse; font-size:13px; }
        th, td { padding:10px 9px; border:1px solid var(--line); text-align:left; vertical-align:top; }
        th { color:var(--muted); background:var(--soft); font-size:12px; font-weight:700; }
        th:first-child, td:first-child { width:42px; text-align:center; }
        th:nth-child(3), td:nth-child(3) { width:58px; text-align:right; }
        th:nth-child(4), td:nth-child(4) { width:82px; }
        th:nth-child(5), td:nth-child(5), th:nth-child(6), td:nth-child(6) { width:120px; text-align:right; }
        .transaction-table { border:1px solid var(--line); }
        .transaction-table tfoot td { padding:9px; }
        .terbilang-cell { min-height:112px; color:#475569; font-style:italic; line-height:1.55; text-align:left !important; vertical-align:top; }
        .terbilang-label, .terbilang-value { display:block; text-align:left !important; }
        .terbilang-label { margin-bottom:5px; color:var(--text); font-style:normal; }
        .summary-label { width:120px; font-weight:600; text-align:left; }
        .transaction-table tfoot td.summary-label { width:auto; padding:9px; text-align:left; }
        .summary-amount { width:120px; text-align:right; white-space:nowrap; }
        .summary-total td { border-top:2px solid var(--text); font-size:16px; font-weight:750; }
        .payment-date { margin-top:8px; padding-right:12px; color:var(--muted); text-align:right; }
        .closing { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:32px; margin-top:24px; color:var(--muted); text-align:center; }
        .closing > div { min-height:76px; }
        .closing-name { display:block; margin-top:60px; color:var(--text); font-weight:700; }
        .closing-license { color:var(--muted); font-size:12px; }
        .footer { margin-top:16px; padding-top:10px; border-top:1px solid var(--line); color:var(--muted); text-align:center; font-size:11px; line-height:1.6; }
        @page { size:A4; margin:14mm; }
        @media (max-width:700px) { body { padding:14px; } .header { display:block; } .header-meta { margin-top:18px; } .meta-value { text-align:left; } .terbilang-cell { min-height:0; } .summary-label, .summary-amount { width:auto; } .payment-date { padding-right:0; text-align:left; } }
        @media print { body { padding:0; font-size:12px; } .actions { display:none !important; } .document { max-width:none; } .terbilang-cell, th { background:#fff; } .transaction-table { page-break-inside:avoid; } }
    </style>
</head>
<body>
@php
    $pasien = $trx->pasien;
    $dokter = $trx->dokter;
    $kasir = $trx->kasir;
    $fmt = fn ($value) => number_format((int) $value, 0, ',', '.');
    $rawTrx = preg_replace('/[^A-Za-z0-9]/', '', (string) $trx->id_transaksi);
    $invoiceFallback = 'INV-'.($trx->tgl_transaksi?->format('Ymd') ?? now()->format('Ymd')).'-'.substr($rawTrx, -6);
    $displayInvoice = $trx->invoiceNumber() ?: $invoiceFallback;
    $paymentStatus = $latestPayment?->status_pembayaran ?? $trx->status_pembayaran;
    $statusLabel = match ($paymentStatus) {
        'paid_by_customer', 'settled_to_bank', 'paid' => 'Lunas',
        'pending' => 'Menunggu Pembayaran',
        'unpaid', null, '' => 'Belum Lunas',
        'failed', 'expired' => 'Pembayaran Gagal',
        default => 'Belum Lunas',
    };
    $methodLabel = match ($latestPayment?->metode_pembayaran) {
        'cash' => 'Tunai',
        'qris' => 'QRIS',
        default => $latestPayment?->metode_pembayaran ? ucfirst((string) $latestPayment->metode_pembayaran) : '-',
    };
    $patientReference = $pasien?->no_rm ?: $pasien?->id_pasien;
@endphp
<div class="actions no-print"><button type="button" onclick="window.print()">Cetak</button></div>
<div class="document">
    <header class="header">
        <div class="header-brand">
            <h1 class="title">FAKTUR PENJUALAN</h1>
            <div class="pharmacy">{{ $apotekName }}</div>
            @if ($apotekSia !== '')<div class="pharmacy-detail">SIA: {{ $apotekSia }}</div>@endif
            @if ($apotekAddress !== '')<div class="pharmacy-detail">{{ $apotekAddress }}</div>@endif
            @if ($apotekPhone !== '')<div class="pharmacy-detail">Telp.: {{ $apotekPhone }}</div>@endif
        </div>
        <div class="header-meta">
            <div class="meta-row"><span class="meta-label">No. Faktur</span><span class="meta-value">{{ $displayInvoice }}</span></div>
            <div class="meta-row"><span class="meta-label">No. Transaksi</span><span class="meta-value">{{ $trx->no_transaksi ?: $trx->id_transaksi }}</span></div>
            <div class="meta-row"><span class="meta-label">Tanggal</span><span class="meta-value">{{ optional($trx->tgl_transaksi)->format('d-m-Y') ?? '-' }}</span></div>
            <div class="meta-row"><span class="meta-label">Metode</span><span class="meta-value">{{ $methodLabel }}</span></div>
            <div class="meta-row"><span class="meta-label">Status</span><span class="meta-value status">{{ $statusLabel }}</span></div>
            <div class="meta-row"><span class="meta-label">Kasir</span><span class="meta-value">{{ $kasir?->user?->name ?? '-' }}</span></div>
        </div>
    </header>

    <section class="section">
        <div class="recipient">
            <span class="recipient-label">Kepada:</span>
            <span class="recipient-name">{{ $pasien?->nama_pasien ?? '-' }}</span>
            @if ($patientReference)<div class="muted">{{ $patientReference }}</div>@endif
        </div>
    </section>

    <section class="section">
        <table class="transaction-table">
            <thead><tr><th>No.</th><th>Nama Item / Barang-Jasa</th><th>Qty</th><th>Satuan</th><th>Harga Satuan</th><th>Subtotal</th></tr></thead>
            <tbody>
            @forelse ($trx->detailTransaksis as $index => $detail)
                @php
                    $itemName = $detail->nama_item_snapshot ?? '-';
                    if ((string) $detail->id_item === 'JSA001' && $dokter?->user?->name) {
                        $itemName = 'Konsultasi dengan '.$dokter->user->name;
                    }
                @endphp
                <tr><td>{{ $index + 1 }}</td><td>{{ $itemName }}@if ((string) $detail->id_item === 'JSA001' && $dokter?->nomor_izin_praktik)<span class="service-detail">SIP: {{ $dokter->nomor_izin_praktik }}</span>@endif</td><td>{{ $detail->qty }}</td><td>{{ ($detail->item_type_snapshot ?? $detail->item?->tipe_item) === 'jasa'
                    ? (trim((string) $detail->satuan_snapshot) !== '' ? $detail->satuan_snapshot : '-')
                    : ($detail->satuan_snapshot ?? $detail->item?->satuan ?? '-') }}</td><td>{{ $fmt($detail->harga_satuan) }}</td><td>{{ $fmt($detail->subtotal) }}</td></tr>
            @empty
                <tr><td colspan="6" class="muted">Tidak ada item.</td></tr>
            @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="3" rowspan="3" class="terbilang-cell"><span class="terbilang-label">Terbilang:</span><span class="terbilang-value">{{ $terbilang }}</span></td>
                    <td colspan="2" class="summary-label">Subtotal</td>
                    <td class="summary-amount">{{ $fmt($subtotal) }}</td>
                </tr>
                <tr>
                    <td colspan="2" class="summary-label">Diskon</td>
                    <td class="summary-amount">{{ $fmt($diskon) }}</td>
                </tr>
                <tr class="summary-total">
                    <td colspan="2" class="summary-label">Total</td>
                    <td class="summary-amount">{{ $fmt($total) }}</td>
                </tr>
            </tfoot>
        </table>
    </section>
    <div class="payment-date"><strong>Tanggal Pembayaran:</strong> {{ $latestPayment?->tgl_pembayaran?->format('d-m-Y H:i') ?? '-' }}</div>

    <div class="closing">
        <div>Penerima,</div>
        <div>Hormat kami,<span class="closing-name">{{ $apotekerName !== '' ? $apotekerName : $apotekName }}</span>@if ($apotekerSipa !== '')<span class="closing-license">SIPA: {{ $apotekerSipa }}</span>@endif</div>
    </div>
    <footer class="footer">Terima kasih atas kunjungan Anda.<br>Dokumen dicetak pada {{ now()->format('d-m-Y H:i') }}</footer>
</div>
</body>
</html>
