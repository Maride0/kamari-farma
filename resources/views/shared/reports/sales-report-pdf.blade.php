<!doctype html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <title>Laporan Pendapatan</title>
        <style>
            @page {
                margin: 30mm 12mm 18mm;
            }
            @page :first {
                margin-top: 12mm;
            }
            body {
                font-family: DejaVu Sans, Arial, sans-serif;
                font-size: 11px;
                color: #111827;
            }
            .header {
                text-align: center;
                margin-bottom: 16px;
            }
            .header h1 {
                font-size: 16px;
                margin: 0;
                font-weight: 700;
                letter-spacing: 0.6px;
            }
            .header .sub {
                font-size: 12px;
                margin: 2px 0;
            }
            .header .period {
                font-size: 11px;
                margin-top: 6px;
            }
            table {
                width: 100%;
                border-collapse: collapse;
            }
            th,
            td {
                border: 1px solid #d1d5db;
                padding: 6px 8px;
                vertical-align: top;
            }
            th {
                background: #f3f4f6;
                text-align: left;
                font-weight: 700;
            }
            thead { display: table-header-group; }
            tbody { display: table-row-group; }
            tr { page-break-inside: avoid; break-inside: avoid; }
            td { overflow-wrap: break-word; word-wrap: break-word; }
            .revenue-transactions { table-layout: fixed; }
            .revenue-transactions th,
            .revenue-transactions td { padding: 6px 5px; line-height: 1.4; }
            .revenue-transactions th { white-space: nowrap; }
            .revenue-transactions .transaction-components {
                white-space: normal;
                overflow-wrap: normal;
                word-wrap: normal;
                word-break: normal;
                text-align: left;
                vertical-align: top;
            }
            .operational-intro { page-break-after: avoid; }
            .report-summary { page-break-inside: avoid; break-inside: avoid; }
            .summary-row:first-child { page-break-after: avoid; }
            td.text-right { white-space: nowrap; }
            .text-right {
                text-align: right;
            }
            .text-center {
                text-align: center;
            }
            .summary-row td {
                font-weight: 700;
                background: #f9fafb;
            }
        </style>
    </head>
    <body>
        <div class="header full-facility-header">
            @include('shared.reports.facility-logo')
            <h1>LAPORAN PENDAPATAN</h1>
            <div class="sub">Apotek Kamari Farma</div>
            <div class="period">Periode Pembayaran: {{ $periodLabel }}</div>
            <div>Metode: {{ strtoupper($filters['method'] ?? '') ?: 'SEMUA' }}</div>
            <div>Pencarian: {{ filled($filters['q'] ?? null) ? $filters['q'] : 'Semua transaksi' }}</div>
        </div>

        <p style="font-size: 10px;">Pendapatan apotek dan rincian transaksi berdasarkan pembayaran yang berhasil.</p>
        @isset($accounting)
            @include('shared.reports.revenue-accounting-summary', ['accountingPdf' => true])
        @endisset
        <div class="operational-intro">
            <h2 style="font-size: 12px;">Ringkasan Transaksi</h2>
            <p style="font-size: 9px;">Ringkasan transaksi obat dan layanan berdasarkan pembayaran yang berhasil.</p>
        </div>

        <table class="revenue-transactions">
            <thead>
                <tr>
                    <th title="Tanggal pembayaran pelanggan" style="width: 12%;">Tanggal</th>
                    <th style="width: 15%;">No. Transaksi</th>
                    <th class="transaction-components" style="width: 29%;">Jenis Transaksi</th>
                    <th style="width: 8%;">Metode</th>
                    <th class="text-right" title="Subtotal sebelum diskon transaksi" style="width: 13%;">Subtotal</th>
                    <th class="text-right" style="width: 10%;">Diskon</th>
                    <th class="text-right" title="Total tagihan setelah diskon transaksi" style="width: 13%;">Total Tagihan</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($transactions as $trx)
                    <tr>
                        <td>{{ \Carbon\Carbon::parse($trx->report_payment_at ?? $trx->tgl_transaksi)->format('d/m/Y') }}</td>
                        <td>{{ $trx->no_transaksi }}</td>
                        <td class="transaction-components">{{ $trx->jenis_transaksi }}</td>
                        <td>{{ strtoupper((string) $trx->metode) }}</td>
                        <td class="text-right">{{ number_format($trx->pdf_subtotal ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">{{ number_format($trx->diskon_laporan ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">{{ number_format($trx->pdf_total ?? 0, 0, ',', '.') }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center">Tidak ada data pendapatan pada periode ini.</td>
                    </tr>
                @endforelse
            </tbody>
            <tbody class="report-summary">
                <tr class="summary-row">
                    <td colspan="4">{{ $dailyLabel }}</td>
                    <td class="text-right">{{ number_format($dailyTotals['subtotal'] ?? 0, 0, ',', '.') }}</td>
                    <td class="text-right">{{ number_format($dailyTotals['diskon'] ?? 0, 0, ',', '.') }}</td>
                    <td class="text-right">{{ number_format($dailyTotals['total'] ?? 0, 0, ',', '.') }}</td>
                </tr>
                <tr class="summary-row">
                    <td colspan="4">{{ $monthLabel }}</td>
                    <td class="text-right">{{ number_format($monthTotals['subtotal'] ?? 0, 0, ',', '.') }}</td>
                    <td class="text-right">{{ number_format($monthTotals['diskon'] ?? 0, 0, ',', '.') }}</td>
                    <td class="text-right">{{ number_format($monthTotals['total'] ?? 0, 0, ',', '.') }}</td>
                </tr>
            </tbody>
        </table>
    </body>
</html>
