@php
    $periodFrom = $filters['from'] ?? null;
    $periodTo = $filters['to'] ?? null;

    $formatPeriod = function ($value) {
        if (!$value) return '-';
        try {
            // DATE values are calendar dates; timezone-aware values represent instants.
            // Eloquent serializes Jakarta midnight as the previous UTC evening.
            return \Carbon\CarbonImmutable::parse($value, 'Asia/Jakarta')
                ->setTimezone('Asia/Jakarta')->format('d/m/Y');
        } catch (\Throwable $e) {
            return $value;
        }
    };

    $periodLabel = match (true) {
        ! $periodFrom && ! $periodTo => 'Semua tanggal',
        ! $periodFrom => 'Sampai '.$formatPeriod($periodTo),
        ! $periodTo => 'Sejak '.$formatPeriod($periodFrom),
        default => $formatPeriod($periodFrom).' s/d '.$formatPeriod($periodTo),
    };

    $formatAmount = function ($value) {
        if ($value === null || $value === '' || (float) $value == 0.0) return '-';
        $number = (float) $value;
        $hasDecimals = abs($number - floor($number)) > 0.00001;
        return 'Rp '.number_format($number, $hasDecimals ? 2 : 0, ',', '.');
    };

    $translateKeterangan = function ($value) {
        $map = [
            'Accounts receivable' => 'Piutang usaha',
            'Customer payment' => 'Pembayaran pelanggan',
            'Revenue recognition' => 'Pengakuan pendapatan',
        ];
        return $map[$value] ?? $value;
    };

    $get = function ($row, $key, $default = null) {
        return data_get($row, $key, $default);
    };

    $cleanAkunLabel = function ($kode, $nama) {
        $kode = trim((string) $kode);
        $nama = trim((string) $nama);
        if ($kode === '' && $nama === '') return '';
        if ($kode === '') return $nama;
        if ($nama === '') return $kode;

        return $kode . ' — ' . $nama;
    };

    $entriesByGroup = $entriesByGroup instanceof \Illuminate\Support\Collection
        ? $entriesByGroup->toArray()
        : ($entriesByGroup ?? []);

    $groupDisplays = $groupDisplays instanceof \Illuminate\Support\Collection
        ? $groupDisplays->toArray()
        : ($groupDisplays ?? []);

    $groupTotals = $groupTotals instanceof \Illuminate\Support\Collection
        ? $groupTotals->toArray()
        : ($groupTotals ?? []);

    $groupKeys = array_keys($entriesByGroup);

    $groupOrder = collect($groupKeys)
        ->map(function ($key) use ($groupDisplays) {
            $display = $groupDisplays[$key] ?? [];
            return [
                'key' => $key,
                'tanggal' => $display['tanggal_jurnal'] ?? ($display['tanggal_fmt'] ?? ''),
                'ref' => $display['display_ref'] ?? '',
            ];
        })
        ->sort(function ($a, $b) {
            if ($a['tanggal'] === $b['tanggal']) {
                return strcmp($a['ref'], $b['ref']);
            }
            return strcmp($a['tanggal'], $b['tanggal']);
        })
        ->values();

    $descriptionParts = $descriptionParts ?? static fn ($value) => [$value];

    $amountFontSize = $amountFontSize ?? static fn ($value) => 8.5;

    $totalDebit = 0;
    $totalKredit = 0;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Jurnal Umum</title>
    <style>
        @page { margin: 32mm 12mm 18mm; }
        @page :first { margin-top: 12mm; }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9pt;
            color: #000;
            line-height: 1.4;
        }

        .facility-header { text-align: center; border-bottom: 1px solid #000; padding-bottom: 8px; }
        h1 { font-size: 13pt; margin: 3px 0; }
        p { margin: 5px 0; }

        table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        thead { display: table-header-group; }
        tbody { display: table-row-group; }
        table { page-break-inside: auto; }

        th, td {
            border: 1px solid #555;
            padding: 5px;
            vertical-align: top;

            white-space: normal;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        thead th {
            background: #eee;
            font-weight: bold;
            font-size: 9pt;
        }

        tr { page-break-inside: avoid; break-inside: avoid; }
        .journal-totals { page-break-inside: avoid; break-inside: avoid; }

        tr.group-bottom td {
            border-bottom: 1.5px solid #555;
        }

        .col-date   { width: 10%; }
        .col-ref    { width: 14%; }
        .col-description { width: 24%; }
        .col-akun   { width: 24%; }
        .col-debit,
        .col-kredit { width: 14%; text-align: right; }

        td.col-debit, td.col-kredit {
            white-space: nowrap;
            overflow-wrap: normal;
            word-break: normal;
            font-size: 8.5pt;
        }

        /* kolom tanggal jangan di-wrap */
        th.col-date,
        td.col-date {
            white-space: nowrap !important;
            overflow-wrap: normal !important;
            word-break: normal !important;
            padding-left: 4px;
            padding-right: 4px;
            font-size: 8.5pt;
        }

        .akun-line { font-weight: bold; font-size: 9pt; }
        .event-line { font-weight: bold; font-size: 9pt; }
        .context-line { font-size: 8pt; color: #444; margin-top: 2px; }

        .keterangan-line {
            font-size: 9pt;
            color: #444;
            margin-top: 2px;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .credit-indent { padding-left: 20px; }

        .jumlah-row td {
            font-weight: bold;
            border-top: 2px solid #555;
            border-bottom: 2px solid #555;
        }
    </style>
</head>
<body>
    <div class="report-header facility-header">
        @include('shared.reports.facility-logo')
        <h1>APOTEK KAMARI FARMA</h1>
        <h1>LAPORAN JURNAL UMUM</h1>
    </div>
    <p>Periode: {{ $periodLabel }}</p>

    <table>
        <thead>
            <tr>
                <th class="col-date">Tanggal</th>
                <th class="col-ref">Referensi</th>
                <th class="col-description">Keterangan</th>
                <th class="col-akun">Akun</th>
                <th class="col-debit">Debit</th>
                <th class="col-kredit">Kredit</th>
            </tr>
        </thead>
        @foreach ($groupOrder as $group)
            @php
                $groupKey = $group['key'];
                $display = $groupDisplays[$groupKey] ?? [];
                $entries = collect($entriesByGroup[$groupKey] ?? [])->values();
                $context = \App\View\JournalPdfContext::group($groupKey, $display, (array) $entries->first());
            @endphp
            <tbody class="journal-group">
            @foreach ($entries as $entry)
                @php
                    $kreditValue = (float) $get($entry, 'kredit', 0);
                    $debitValue = (float) $get($entry, 'debit', 0);
                    $firstEntry = $loop->first;
                    $entryIsLast = $loop->last;
                    $journalDate = $get($entry, 'tgl_jurnal', $get($entry, 'tanggal_fmt'));
                    $dateCell = $journalDate ? $formatPeriod($journalDate) : ($display['tanggal_fmt'] ?? '');
                    $totalDebit += $debitValue;
                    $totalKredit += $kreditValue;
                    $description = $get($entry, 'presentation_description', $context['known_event'] ? '' : $translateKeterangan($get($entry, 'display_keterangan', $get($entry, 'keterangan', ''))));
                    $parts = $descriptionParts($description);
                    $name = $get($entry, 'coa.nama_akun', $get($entry, 'nama_akun', ''));
                    $accountParts = $descriptionParts($cleanAkunLabel($get($entry, 'kode_akun', ''), $name), 0.24);
                    $partCount = max(count($parts), count($accountParts));
                @endphp
                @for ($part = 0; $part < $partCount; $part++)
                    <tr class="{{ $entryIsLast && $part === $partCount - 1 ? 'group-bottom' : 'group-continue' }} journal-entry {{ $part === 0 ? '' : 'description-continuation' }}">
                        <td class="col-date">{{ $part === 0 ? $dateCell : '' }}</td>
                        <td class="col-ref">{{ $context['reference'] }}</td>
                        <td class="col-description">
                            @if ($firstEntry && $part === 0)
                                <div class="event-line">{{ $context['event'] }}</div>
                                @if ($context['secondary'])<div class="context-line">{{ $context['secondary'] }}</div>@endif
                            @endif
                            @if (filled($parts[$part] ?? ''))<div class="keterangan-line">{{ $parts[$part] }}</div>@endif
                        </td>
                        <td class="col-akun"><div class="akun-line">{{ $accountParts[$part] ?? '' }}</div></td>
                        <td class="col-debit" style="font-size: {{ $amountFontSize($formatAmount($debitValue)) }}pt">{{ $part === 0 ? $formatAmount($debitValue) : '' }}</td>
                        <td class="col-kredit" style="font-size: {{ $amountFontSize($formatAmount($kreditValue)) }}pt">{{ $part === 0 ? $formatAmount($kreditValue) : '' }}</td>
                    </tr>
                @endfor
            @endforeach
            </tbody>
        @endforeach
        <tbody class="journal-totals">
            <tr class="jumlah-row">
                <td colspan="4">Jumlah</td>
                <td class="col-debit" style="font-size: {{ $amountFontSize($formatAmount($totalDebit)) }}pt">{{ $formatAmount($totalDebit) }}</td>
                <td class="col-kredit" style="font-size: {{ $amountFontSize($formatAmount($totalKredit)) }}pt">{{ $formatAmount($totalKredit) }}</td>
            </tr>
        </tbody>
    </table>
</body>
</html>
