<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice / Struk</title>
    <style>
        :root {
            --text: #111827;
            --muted: #6b7280;
            --border: #e5e7eb;
            --bg: #ffffff;
            --accent: #0f766e;
        }
        body {
            font-family: "Helvetica Neue", Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            margin: 0;
            padding: 24px;
        }
        .container {
            max-width: 900px;
            margin: 0 auto;
        }
        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            border-bottom: 2px solid var(--border);
            padding-bottom: 12px;
            margin-bottom: 16px;
        }
        .title {
            font-size: 24px;
            font-weight: 700;
            letter-spacing: 0.5px;
        }
        .meta {
            font-size: 13px;
            color: var(--muted);
            line-height: 1.6;
            text-align: right;
        }
        .section {
            margin-bottom: 18px;
        }
        .section h3 {
            font-size: 14px;
            margin: 0 0 8px;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: var(--accent);
        }
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 12px;
        }
        .card {
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 12px;
            font-size: 13px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        th, td {
            border-bottom: 1px solid var(--border);
            padding: 10px 8px;
            text-align: left;
        }
        th {
            background: #f9fafb;
            font-weight: 600;
        }
        .text-right {
            text-align: right;
        }
        .muted {
            color: var(--muted);
        }
        .summary {
            max-width: 360px;
            margin-left: auto;
        }
        .summary-row {
            display: flex;
            justify-content: space-between;
            padding: 6px 0;
            font-size: 13px;
        }
        .summary-row.total {
            font-weight: 700;
            border-top: 1px solid var(--border);
            margin-top: 6px;
            padding-top: 10px;
        }
        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 12px;
            background: #eef2ff;
            color: #3730a3;
        }
        .footer {
            margin-top: 24px;
            font-size: 12px;
            color: var(--muted);
            text-align: center;
        }
        .actions {
            margin-bottom: 16px;
        }
        .actions button {
            background: var(--accent);
            color: #fff;
            border: none;
            border-radius: 6px;
            padding: 8px 14px;
            cursor: pointer;
        }
        @media print {
            .actions {
                display: none;
            }
            body {
                padding: 0;
            }
        }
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
        $dokterSpesialisasi = trim((string) ($dokter?->spesialisasi ?? ''));
        $showSpesialisasi = $dokterSpesialisasi !== '' && strtolower($dokterSpesialisasi) !== 'umum';
    @endphp
    <div class="container">
        <div class="actions no-print">
            <button onclick="window.print()">Print</button>
        </div>

        <div class="header">
            <div>
                <div class="title">INVOICE / STRUK</div>
                <div class="muted">No. Invoice: {{ $displayInvoice }}</div>
                <div class="muted">No. Transaksi: {{ $trx->id_transaksi }}</div>
                <div class="muted">Tanggal: {{ optional($trx->tgl_transaksi)->format('d M Y') ?? '-' }}</div>
            </div>
            <div class="meta">
                <div>Status Pembayaran</div>
                <div class="badge">{{ $trx->status_pembayaran }}</div>
            </div>
        </div>

        <div class="section">
            <h3>Parties</h3>
            <div class="grid">
                <div class="card">
                    <strong>Pasien</strong><br>
                    {{ $pasien?->no_rm ?? $pasien?->id_pasien ?? '-' }}<br>
                    <span class="muted">{{ $pasien?->jenis_kelamin ?? '-' }} · {{ $pasien?->tgl_lahir ? $pasien->tgl_lahir->format('d M Y') : '-' }}</span><br>
                    <span class="muted">{{ $pasien?->no_telp ?? '-' }}</span><br>
                    <span class="muted">{{ $pasien?->alamat ?? '-' }}</span>
                </div>
                <div class="card">
                    <strong>Dokter</strong><br>
                    {{ $dokter?->user?->name ?? $dokter?->id_dokter ?? '-' }}<br>
                    @if ($showSpesialisasi)
                        <span class="muted">{{ $dokterSpesialisasi }}</span>
                    @endif
                </div>
                <div class="card">
                    <strong>Kasir</strong><br>
                    {{ $kasir?->user?->name ?? $kasir?->id_kasir ?? '-' }}<br>
                    @if (! empty($kasir?->shift_jaga))
                        <span class="muted">Shift: {{ $kasir->shift_jaga }}</span>
                    @endif
                </div>
            </div>
        </div>

        <div class="section">
            <h3>Items</h3>
            <table>
                <thead>
                    <tr>
                        <th>Nama Item</th>
                        <th class="text-right">Qty</th>
                        <th>Satuan</th>
                        <th class="text-right">Harga Satuan</th>
                        <th class="text-right">Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($trx->detailTransaksis as $detail)
                        <tr>
                            <td>{{ $detail->nama_item_snapshot ?? '-' }}</td>
                            <td class="text-right">{{ $detail->qty }}</td>
                            <td>{{ $detail->satuan_snapshot ?? $detail->item?->satuan ?? '-' }}</td>
                            <td class="text-right">{{ $fmt($detail->harga_satuan) }}</td>
                            <td class="text-right">{{ $fmt($detail->subtotal) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="muted">Tidak ada item.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="section">
            <h3>Summary</h3>
            <div class="summary">
                <div class="summary-row">
                    <span>Subtotal</span>
                    <span>{{ $fmt($subtotal) }}</span>
                </div>
                <div class="summary-row">
                    <span>Diskon</span>
                    <span>{{ $fmt($diskon) }}</span>
                </div>
                <div class="summary-row">
                    <span>PPN</span>
                    <span>{{ $fmt($ppn) }}</span>
                </div>
                <div class="summary-row total">
                    <span>Total Tagihan</span>
                    <span>{{ $fmt($total) }}</span>
                </div>
            </div>
        </div>

        <div class="section">
            <h3>Payment</h3>
            <div class="card">
                @if ($latestPayment)
                    <div>Metode: <strong>{{ $latestPayment->metode_pembayaran }}</strong></div>
                    <div>Status: <strong>{{ $latestPayment->status_pembayaran }}</strong></div>
                    <div>Gross: {{ $fmt($latestPayment->gross_amount ?? 0) }}</div>
                    <div>Fee MDR: {{ $fmt($latestPayment->fee_mdr ?? 0) }}</div>
                    <div>Net: {{ $fmt($latestPayment->net_amount ?? 0) }}</div>
                    @if (! empty($latestPayment->order_id))
                        <div>Order ID: {{ $latestPayment->order_id }}</div>
                    @endif
                @else
                    <div class="muted">Belum ada pembayaran.</div>
                @endif
            </div>
        </div>

        <div class="footer">
            Terima kasih atas kunjungan Anda. Printed at {{ now()->format('d M Y H:i') }}
        </div>
    </div>
</body>
</html>
