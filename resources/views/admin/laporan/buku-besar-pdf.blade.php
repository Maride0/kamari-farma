<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Buku Besar</title>
    <style>
        @page { margin: 32mm 12mm 18mm; }
        @page :first { margin-top: 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; line-height: 1.4; color: #000; }
        .facility-header { text-align: center; border-bottom: 1px solid #000; padding-bottom: 8px; }
        h1 { font-size: 13pt; margin: 3px 0; }
        p { margin: 5px 0; }
        .account-heading { page-break-after: avoid; break-after: avoid; }
        table { width: 100%; table-layout: fixed; border-collapse: collapse; page-break-inside: auto; }
        thead { display: table-header-group; }
        tbody { display: table-row-group; }
        tr { page-break-inside: avoid; break-inside: avoid; }
        th, td { padding: 5px; border: 1px solid #555; vertical-align: top; overflow-wrap: anywhere; word-wrap: break-word; }
        th { background: #eee; font-weight: bold; }
        .money { text-align: right; }
        .reference { color: #444; margin-top: 3px; }
    </style>
</head>
<body>
    {{-- Same facility-name convention/source as the existing General Journal PDF. --}}
    <div class="facility-header">
        @include('shared.reports.facility-logo')
        <h1>APOTEK KAMARI FARMA</h1><h1>BUKU BESAR</h1></div>
    <p>Periode: {{ $periodLabel }}</p>
    @if (filled($filters['q'] ?? null)) <p>Pencarian: {{ $filters['q'] }}</p> @endif
    <p class="account-heading">Akun: {{ $accountLabel }}</p>
    <table class="ledger-table">
        <thead><tr>
            <th style="width: 10%">Tanggal</th>
            <th style="width: 14%">Referensi</th>
            <th style="width: 24%">Keterangan</th>
            <th style="width: 16%">Akun</th>
            <th style="width: 12%" class="money">Debit</th>
            <th style="width: 12%" class="money">Kredit</th>
            <th style="width: 12%" class="money">{{ $normalBalance === 'K' ? 'Saldo (K)' : 'Saldo (D)' }}</th>
        </tr></thead>
        <tbody>
            @forelse ($entries as $entry)
                @php
                    $reference = $ledgerReferences[$entry->id] ?? [];
                    $labels = $cellParts($reference['label'] ?? ($entry->keterangan ?? '-'), 0.24);
                    $references = $cellParts($reference['reference'] ?? ($entry->ref_id ?? '-'), 0.14);
                    $accounts = $cellParts($accountLabel, 0.16);
                    $partCount = max(count($labels), count($references), count($accounts));
                @endphp
                @for ($part = 0; $part < $partCount; $part++)
                    <tr class="{{ $part === 0 ? 'ledger-entry' : 'ledger-continuation' }}">
                        <td>{{ $part === 0 ? optional($entry->tgl_jurnal)->format('d-m-Y') : '' }}</td>
                        <td><div class="reference">{{ $references[$part] ?? '' }}</div></td>
                        <td><div class="description">{{ $labels[$part] ?? '' }}</div></td>
                        <td>{{ $accounts[$part] ?? '' }}</td>
                        <td class="money">{{ $part === 0 ? ($entry->posisi_dr_cr === 'D' ? number_format($entry->nominal, 0, ',', '.') : '-') : '' }}</td>
                        <td class="money">{{ $part === 0 ? ($entry->posisi_dr_cr === 'K' ? number_format($entry->nominal, 0, ',', '.') : '-') : '' }}</td>
                        <td class="money">{{ $part === 0 ? number_format($runningBalances[$entry->id] ?? 0, 0, ',', '.') : '' }}</td>
                    </tr>
                @endfor
            @empty
                <tr><td colspan="7">Tidak ada mutasi untuk akun ini.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
