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
            <h1>LAPORAN HONOR DOKTER</h1>
            <div class="sub">Apotek Kamari Farma</div>
            <div class="period">
                Periode: {{ sprintf('%04d-%02d', $filters['year'], $filters['month']) }}
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th style="width: 16%;">Nama Dokter</th>
                    <th class="text-right" style="width: 22%;">Honor Timbul</th>
                    <th class="text-right" style="width: 22%;">Honor Dibayar</th>
                    <th class="text-right" style="width: 22%;">Sisa Utang Honor</th>
                    <th class="text-center" style="width: 18%;">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($transactions as $trx)
                    <tr>
                        <td>{{ $trx->dokter?->user?->name ?? '-' }}</td>
                        <td class="text-right">Rp {{ number_format($trx->honor_timbul ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format($trx->honor_dibayar ?? 0, 0, ',', '.') }}</td>
                        <td class="text-right">Rp {{ number_format($trx->sisa_honor ?? 0, 0, ',', '.') }}</td>
                        <td class="text-center">{{ $trx->status_honor ?? '-' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-center">Tidak ada honor dokter yang timbul pada periode ini.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr class="summary-row">
                    <td colspan="3">{{ $dailyLabel }}</td>
                    <td class="text-right">Rp {{ number_format($dailyTotal ?? 0, 0, ',', '.') }}</td>
                    <td></td>
                </tr>
                <tr class="summary-row">
                    <td colspan="3">{{ $monthLabel }}</td>
                    <td class="text-right">Rp {{ number_format($monthTotal ?? 0, 0, ',', '.') }}</td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </body>
</html>
