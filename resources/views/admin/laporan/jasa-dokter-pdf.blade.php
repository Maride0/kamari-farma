<!doctype html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <title>Laporan Honor Dokter</title>
        <style>
            @page {
                margin: 24px 28px;
            }
            body {
                font-family: DejaVu Sans, Arial, sans-serif;
                font-size: 10px;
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
                padding: 6px 6px;
                vertical-align: top;
            }
            th {
                background: #f3f4f6;
                text-align: left;
                font-weight: 700;
            }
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
        <div class="header">
            <h1>LAPORAN GAJI DOKTER</h1>
            <div class="sub">Apotek Kamari Farma</div>
            <div class="period">
                Periode:
                @if (! empty($filters['from']) && ! empty($filters['to']))
                    {{ \Carbon\Carbon::parse($filters['from'])->format('d/m/Y') }} - {{ \Carbon\Carbon::parse($filters['to'])->format('d/m/Y') }}
                @elseif (! empty($filters['from']))
                    {{ \Carbon\Carbon::parse($filters['from'])->format('d/m/Y') }} - Sekarang
                @elseif (! empty($filters['to']))
                    Sampai {{ \Carbon\Carbon::parse($filters['to'])->format('d/m/Y') }}
                @else
                    Semua Periode
                @endif
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th style="width: 16%;">Nama Dokter</th>
                    <th class="text-center" style="width: 8%;">Jumlah Pasien</th>
                    <th class="text-right" style="width: 10%;">Tarif Konsultasi</th>
                    <th class="text-right" style="width: 10%;">Total Penerimaan</th>
                    <th class="text-center" style="width: 8%;">Persentase Dokter</th>
                    <th class="text-right" style="width: 10%;">Fee Dokter</th>
                    <th class="text-right" style="width: 10%;">Fee Apotek</th>
                    <th class="text-right" style="width: 9%;">Terbayar</th>
                    <th class="text-right" style="width: 9%;">Sisa Fee</th>
                    <th class="text-center" style="width: 10%;">Status Pencairan</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($transactions as $trx)
                    <tr>
                        <td>{{ $trx->dokter?->user?->name ?? '-' }}</td>
                        <td class="text-center">{{ $trx->jumlah_transaksi }}</td>
                        <td class="text-right">Rp {{ number_format($trx->tarif_konsultasi ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format($trx->total_jasa ?? 0, 0, ',', '.') }}</td>
                        <td class="text-center">{{ number_format($trx->persentase_dokter ?? 0, 2, ',', '.') }}%</td>
                        <td class="text-right">Rp {{ number_format($trx->bagian_dokter ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format($trx->bagian_apotek ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format($trx->total_terbayar ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format($trx->sisa_bayar ?? 0, 0, ',', '.') }}</td>
                        <td class="text-center">{{ $trx->status_pembayaran_jasa ?? '-' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" class="text-center">Tidak ada transaksi fee dokter pada periode ini.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr class="summary-row">
                    <td colspan="6">{{ $dailyLabel }}</td>
                    <td class="text-right">Rp {{ number_format($dailyTotal ?? 0, 0, ',', '.') }}</td>
                    <td colspan="3"></td>
                </tr>
                <tr class="summary-row">
                    <td colspan="6">{{ $monthLabel }}</td>
                    <td class="text-right">Rp {{ number_format($monthTotal ?? 0, 0, ',', '.') }}</td>
                    <td colspan="3"></td>
                </tr>
            </tfoot>
        </table>
    </body>
</html>
