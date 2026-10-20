<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Bukti Pembayaran Honor Dokter</title>
    <style>
        @page { margin: 80pt 28px 28px; }
        @page :first { margin-top: 28px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
        h1 { font-size: 15px; text-align: center; margin: 18px 0; }
        h2 { font-size: 12px; margin-bottom: 5px; page-break-after: avoid; break-after: avoid; }
        p { margin: 3px 0; }
        .header { text-align: center; border-bottom: 1px solid #333; padding-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { padding: 6px 4px; vertical-align: top; overflow-wrap: break-word; word-wrap: break-word; }
        .details th, .details td { border: 1px solid #777; }
        thead { display: table-header-group; }
        tbody { display: table-row-group; }
        .details { page-break-inside: auto; }
        .details tr { page-break-inside: avoid; break-inside: avoid; }
        .keep-together { page-break-inside: avoid; break-inside: avoid; }
        p { orphans: 2; widows: 2; }
        .money { text-align: right; }
        .summary { margin-top: 12px; page-break-inside: avoid; }
        .signatures { margin-top: 28px; page-break-inside: avoid; text-align: center; }
        .signature-space { height: 65px; }
        .multiline { white-space: pre-wrap; overflow-wrap: break-word; word-wrap: break-word; }
    </style>
</head>
<body>
    <div class="header facility-header">
        @include('shared.reports.facility-logo')
        <h2>{{ $settlement->facility_name_snapshot }}</h2>
        @if (filled($settlement->facility_address_snapshot))<p class="multiline">{{ $settlement->facility_address_snapshot }}</p>@endif
        @if (filled($settlement->facility_phone_snapshot))<p>Telp: {{ $settlement->facility_phone_snapshot }}</p>@endif
        @if (filled($settlement->facility_sia_snapshot))<p>SIA: {{ $settlement->facility_sia_snapshot }}</p>@endif
    </div>
    <h1>BUKTI PEMBAYARAN HONOR DOKTER</h1>
    <p>Referensi: {{ $settlement->settlement_reference }}</p>
    <p>Periode: {{ $periodLabel }}</p>
    <p>Tanggal Bayar: {{ $settlement->paid_at->format('d/m/Y H:i') }}</p>
    <p>Dokter: {{ $settlement->doctor_name_snapshot }}</p>

    <h2>DETAIL HONOR</h2>
    <table class="details">
        <thead><tr>
            <th style="width: 4%">No</th>
            <th style="width: 15%">Tanggal Pengakuan</th>
            <th style="width: 18%">No. Transaksi</th>
            <th style="width: 23%">Pasien / No. RM</th>
            <th style="width: 20%">Nilai Jasa Konsultasi</th>
            <th style="width: 20%">Honor Dokter</th>
        </tr></thead>
        <tbody>
            @foreach ($details as $detail)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $detail->recognition_date->format('d/m/Y') }}</td>
                    <td>{{ $detail->transaction_number_snapshot }}</td>
                    <td>{{ $detail->patient_name_snapshot ?: '-' }}<br>No. RM: {{ $detail->patient_no_rm_snapshot ?: '-' }}</td>
                    <td class="money">Rp {{ number_format($detail->consultation_gross_snapshot, 0, ',', '.') }}</td>
                    <td class="money">Rp {{ number_format($detail->entitlement_amount, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p>Setiap baris mewakili satu hak honor dari jurnal pembayaran. Nilai jasa konsultasi adalah nilai bruto yang tercatat pada rincian settlement.</p>
    @if ($repeatedPayment)
        <p>Beberapa hak honor berasal dari pembayaran yang sama; nilai bruto konsultasi berulang pada baris tersebut dan total berikut adalah jumlah nilai rincian.</p>
    @endif
    <div class="settlement-ending keep-together">
        <div class="summary keep-together">
            <p>Jumlah transaksi honor: {{ $eventCount }}</p>
            <p>Total Nilai Jasa Konsultasi: Rp {{ number_format($consultationGross, 0, ',', '.') }}</p>
            <h2>TOTAL HONOR DIBAYAR: Rp {{ number_format($honorTotal, 0, ',', '.') }}</h2>
            <p>Sumber Pembayaran: {{ $settlement->payment_source === 'cash' ? 'Kas' : 'Bank' }}</p>
            <p>Akun Pembayaran: {{ $settlement->payment_account_code }} — {{ $settlement->payment_account_name_snapshot }}</p>
            @if (filled($settlement->note))<p class="multiline">Catatan: {{ $settlement->note }}</p>@endif
        </div>
        <div class="signature-block keep-together">
            <table class="signatures">
                <tr><td>Penerima / Dokter</td><td>Pembayar / Pihak Apotek</td></tr>
                <tr><td class="signature-space"></td><td></td></tr>
                <tr><td>________________________</td><td>________________________</td></tr>
                <tr><td>{{ $settlement->doctor_name_snapshot }}</td><td>{{ $settlement->payer_name_snapshot ?: 'Pihak Apotek' }}</td></tr>
            </table>
        </div>
    </div>
</body>
</html>
