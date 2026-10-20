@php
    $periodFrom = $filters['from'] ?? null;
    $periodTo = $filters['to'] ?? null;

    $formatPeriod = function ($value) {
        if (!$value) return '-';
        try {
            return \Carbon\Carbon::parse($value)->format('d/m/Y');
        } catch (\Throwable $e) {
            return $value;
        }
    };

    $formatAmount = function ($value) {
        if ($value === null || $value === '' || (float) $value == 0.0) return '-';
        $number = (float) $value;
        $hasDecimals = abs($number - floor($number)) > 0.00001;
        return number_format($number, $hasDecimals ? 2 : 0, ',', '.');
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

        // TANPA " - " (jadi: "111 Kas / Bank")
        return $kode . ' ' . $nama;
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

    $totalDebit = 0;
    $totalKredit = 0;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Jurnal Umum</title>
    <style>
        @page { margin: 30mm 12mm 18mm 12mm; }
        @page :first { margin-top: 12mm; }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10pt;
            color: #000;
            line-height: 1.4;
            padding-top: 2mm;
        }

        .report-header {
            text-align: center;
        }

        .report-title {
            font-size: 15pt;
            font-weight: bold;
            margin: 0;
        }

        .report-subtitle {
            font-size: 10.5pt;
            margin: 0;
        }

        .header-separator {
            border-bottom: 1.5px solid #000;
            margin-top: 6px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        thead { display: table-header-group; }
        tbody { display: table-row-group; }
        table { page-break-inside: auto; }

        th, td {
            border: 1px solid #000;
            padding: 6px;
            vertical-align: top;

            white-space: normal;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        thead th {
            background: #e6e6e6;
            font-weight: bold;
            font-size: 10pt;
            border-bottom: 2px solid #000;
        }

        tr { page-break-inside: avoid; break-inside: avoid; }
        .group-continue { page-break-after: avoid; break-after: avoid; }
        .journal-totals { page-break-inside: avoid; break-inside: avoid; }

        tr.group-bottom td {
            border-bottom: 1.5px solid #000;
        }

        .col-date   { width: 13%; }
        .col-akun   { width: 43%; }
        .col-ref    { width: 16%; }
        .col-debit,
        .col-kredit { width: 14%; text-align: right; }

        /* kolom tanggal jangan di-wrap */
        th.col-date,
        td.col-date {
            white-space: nowrap !important;
            overflow-wrap: normal !important;
            word-break: normal !important;
            padding-left: 4px;
            padding-right: 4px;
            font-size: 9.5pt;
        }

        .akun-line { font-weight: bold; }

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
            border-top: 2px solid #000;
            border-bottom: 2px solid #000;
        }


    </style>
</head>
<body>
    <div class="report-header facility-header">
        @include('shared.reports.facility-logo')
        <div class="report-title">APOTEK KAMARI FARMA</div>
        <div class="report-title">LAPORAN JURNAL UMUM</div>
        <div class="report-subtitle">Periode: {{ $formatPeriod($periodFrom) }} s/d {{ $formatPeriod($periodTo) }}</div>
        <div class="report-subtitle">(Dalam Rupiah)</div>
        <div class="header-separator"></div>
    </div>

    <table>
        <thead>
            <tr>
                <th class="col-date">Tanggal</th>
                <th class="col-akun">Kode Akun dan Keterangan</th>
                <th class="col-ref">Referensi</th>
                <th class="col-debit">Debit</th>
                <th class="col-kredit">Kredit</th>
            </tr>
        </thead>
            @foreach ($groupOrder as $group)
                @php
                    $groupKey = $group['key'];
                    $display = $groupDisplays[$groupKey] ?? [];
                    $reference = $display['reference'] ?? [];
                    $entries = collect($entriesByGroup[$groupKey] ?? [])->values();
                @endphp

                <tbody class="journal-group">
                <tr class="group-continue journal-group-heading">
                    <td colspan="5">
                        <strong>Jenis Jurnal:</strong> {{ $display['jenis_label'] ?? 'Penyesuaian' }}
                        &nbsp; <strong>Referensi:</strong> {{ $display['display_ref'] ?? '-' }}
                        @if (str_starts_with($groupKey, 'payment|'))
                            &nbsp; <strong>Pasien:</strong> {{ $reference['patient_name'] ?? '-' }}
                            &nbsp; <strong>Dokter:</strong> {{ $reference['doctor_name'] ?? '-' }}
                            &nbsp; <strong>No. Transaksi:</strong> {{ $reference['trx_no'] ?? '-' }}
                            &nbsp; <strong>Tanggal Transaksi:</strong> {{ !empty($reference['transaction_date']) ? \Carbon\Carbon::parse($reference['transaction_date'])->format('d-m-Y') : '-' }}
                            &nbsp; <strong>Tanggal Pembayaran:</strong> {{ !empty($reference['payment_date']) ? \Carbon\Carbon::parse($reference['payment_date'])->format('d-m-Y H:i') : '-' }}
                            &nbsp; <strong>Metode:</strong> {{ $reference['payment_method'] === 'cash' ? 'Tunai' : ($reference['payment_method'] === 'qris' ? 'QRIS' : '-') }}
                            &nbsp; <strong>Status:</strong> {{ in_array($reference['payment_status'] ?? null, ['paid_by_customer', 'settled_to_bank'], true) ? 'Berhasil' : ($reference['payment_status'] ?? '-') }}
                            @if (!empty($reference['invoice_no']) || !empty($reference['order_id']))
                                &nbsp; <strong>Invoice / Order:</strong> {{ $reference['invoice_no'] ?? $reference['order_id'] }}
                            @endif
                            @if (!empty($reference['discount']) && str_starts_with($groupKey, 'payment|'))
                                <br><strong>Diskon Transaksi:</strong> {{ rtrim(rtrim(number_format($reference['discount']['percent'], 2, ',', '.'), '0'), ',') }}%
                                &nbsp; <strong>Alokasi Diskon:</strong> Obat Rp {{ number_format($reference['discount']['medicine'], 0, ',', '.') }} · Konsultasi Rp {{ number_format($reference['discount']['consultation'], 0, ',', '.') }} · Layanan lain Rp {{ number_format($reference['discount']['other'], 0, ',', '.') }}
                            @endif
                        @elseif (str_starts_with($groupKey, 'qris_payout|'))
                            &nbsp; <strong>Pasien:</strong> {{ $reference['patient_name'] ?? '-' }}
                            &nbsp; <strong>Dokter:</strong> {{ $reference['doctor_name'] ?? '-' }}
                            &nbsp; <strong>Pembayaran Pelanggan:</strong> {{ !empty($reference['payment_date']) ? \Carbon\Carbon::parse($reference['payment_date'])->format('d-m-Y H:i') : '-' }}
                            &nbsp; <strong>Dana Masuk Bank:</strong> {{ !empty($group['tanggal']) ? \Carbon\Carbon::parse($group['tanggal'])->format('d-m-Y') : '-' }}
                            &nbsp; <strong>Sumber:</strong> Dana QRIS dalam Settlement → Bank
                        @elseif (str_starts_with($groupKey, 'doctor_fee_settlement|'))
                            &nbsp; <strong>Dokter:</strong> {{ $reference['doctor_name'] ?? '-' }}
                            &nbsp; <strong>Periode:</strong> {{ $reference['honor_period'] ?? '-' }}
                            &nbsp; <strong>Tanggal Pembayaran Honor:</strong> {{ !empty($group['tanggal']) ? \Carbon\Carbon::parse($group['tanggal'])->format('d-m-Y') : '-' }}
                            &nbsp; <strong>Sumber:</strong> {{ $reference['settlement_asset_code'] === '111' ? 'Kas' : ($reference['settlement_asset_code'] === '112' ? 'Bank' : ($reference['settlement_asset_name'] ?? '-')) }}
                            &nbsp; <strong>Jumlah Dibayar:</strong> Rp {{ number_format((int) ($reference['settlement_amount'] ?? 0), 0, ',', '.') }}
                            &nbsp; <strong>Status:</strong> Sudah Dibayar
                            &nbsp; <strong>Referensi Settlement:</strong> {{ $group['ref_id'] ?? '-' }}
                        @endif
                    </td>
                </tr>

                @foreach ($entries as $entry)
                    @php
                        $kreditValue = (float) $get($entry, 'kredit', 0);
                        $debitValue  = (float) $get($entry, 'debit', 0);
                        $isCredit    = $kreditValue > 0;

                        $tanggalCell = $loop->first
                            ? ($display['tanggal_fmt'] ?? $get($entry, 'tanggal_fmt', ''))
                            : '';

                        $refCell = $loop->first
                            ? ($display['display_ref'] ?? '')
                            : '';

                        $totalDebit  += $debitValue;
                        $totalKredit += $kreditValue;
                    @endphp

                    @php
                        $entryIsLast = $loop->last;
                        $parts = $descriptionParts($translateKeterangan($get($entry, 'display_keterangan', $get($entry, 'keterangan', ''))));
                    @endphp
                    @foreach ($parts as $part)
                    <tr class="{{ $entryIsLast && $loop->last ? 'group-bottom' : 'group-continue' }} journal-entry {{ $loop->first ? '' : 'description-continuation' }}">
                        <td class="col-date">{{ $loop->first ? $tanggalCell : '' }}</td>
                        <td class="col-akun {{ $isCredit ? 'credit-indent' : '' }}">
                            @if ($loop->first)
                            <div class="akun-line">
                                {{ $cleanAkunLabel($get($entry, 'kode_akun', ''), $get($entry, 'nama_akun', '')) }}
                            </div>
                            @endif
                            <div class="keterangan-line">{{ $part }}</div>
                        </td>
                        <td class="col-ref">{{ $loop->first ? $refCell : '' }}</td>
                        <td class="col-debit">{{ $loop->first ? $formatAmount($debitValue) : '' }}</td>
                        <td class="col-kredit">{{ $loop->first ? $formatAmount($kreditValue) : '' }}</td>
                    </tr>
                    @endforeach
                @endforeach
                </tbody>
            @endforeach

        <tbody class="journal-totals">
            {{-- JUMLAH: merge kolom Tanggal + Kode Akun --}}
            <tr class="jumlah-row">
                <td colspan="2">Jumlah</td>
                <td></td>
                <td class="col-debit">{{ $formatAmount($totalDebit) }}</td>
                <td class="col-kredit">{{ $formatAmount($totalKredit) }}</td>
            </tr>
        </tbody>
    </table>

</body>
</html>
