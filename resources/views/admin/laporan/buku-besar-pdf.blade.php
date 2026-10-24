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
        .ledger-section + .ledger-section { page-break-before: always; }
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
    @if ($allAccounts)<p>Semua Akun — hanya akun dengan mutasi pada periode dan pencarian yang dipilih, termasuk akun nonaktif.</p>@endif
    @if (filled($filters['q'] ?? null)) <p>Pencarian: {{ $filters['q'] }}</p> @endif
    @forelse ($ledgerSections as $section)
        <div class="ledger-section">
            <p class="account-heading">Akun: {{ $section['accountLabel'] }}</p>
            @include('admin.laporan.partials.ledger-pdf-table', $section)
        </div>
    @empty
        <p>Tidak ada mutasi pada periode dan pencarian yang dipilih.</p>
    @endforelse
</body>
</html>
