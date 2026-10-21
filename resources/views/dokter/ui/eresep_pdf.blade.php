<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Resep {{ $number }}</title>
    <style>
        @page { margin: 30mm 20mm 20mm; }
        @page :first { margin-top: 15mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #000; line-height: 1.3; }
        header { text-align: center; border-bottom: 1px solid #000; padding-bottom: 6px; }
        h1 { font-size: 13pt; margin: 8px 0 4px; }
        h2 { font-size: 11pt; margin: 8px 0 4px; page-break-after: avoid; break-after: avoid; }
        p { margin: 3px 0; }
        .facility-table, .identity-columns { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .facility-table td, .identity-columns td { vertical-align: top; overflow-wrap: break-word; }
        .facility-table .logo-cell { width: 27%; vertical-align: middle; }
        .prescription-logo { width: 25mm; height: auto; }
        .facility-table .facility-copy { width: 73%; text-align: left; line-height: 1.15; }
        .facility-copy p { margin: 2px 0; }
        .identity-columns .patient-column { width: 60%; padding-right: 12px; }
        .identity-columns .doctor-column { width: 40%; }
        .prescription-identity { margin: 6px 0; }
        .facility-name { font-size: 16pt; font-weight: bold; }
        .text { white-space: pre-wrap; overflow-wrap: break-word; }
        /* Dompdf may relax avoid for blocks taller than a page; do not use fixed heights or table rows. */
        .print-block { page-break-inside: avoid; break-inside: avoid; }
        .medicine { margin: 8px 0; }
        .composition-heading { page-break-after: avoid; break-after: avoid; }
        p, li { orphans: 2; widows: 2; }
        li { page-break-inside: avoid; break-inside: avoid; }
        .indent { margin-left: 18px; }
        .divider { border-top: 1px solid #000; margin: 8px 0; }
        .signature { margin-top: 16px; text-align: right; page-break-inside: avoid; }
        .signature-space { height: 40px; }
        ul { padding-left: 20px; }
        li { margin-bottom: 5px; }
    </style>
</head>
<body>
    <header class="facility-header">
        <table class="facility-table"><tr><td class="logo-cell"><img class="prescription-logo" src="{{ public_path('images/logo-kamari.png') }}" alt="Logo apotek" /></td><td class="facility-copy">
        <div class="facility-name">{{ $facility['name'] }}</div>
        @if ($facility['address'] !== '') <p class="text">{{ $facility['address'] }}</p> @endif
        @if ($facility['phone'] !== '') <p>Telp. Apotek: {{ $facility['phone'] }}</p> @endif
        @if ($facility['sia'] !== '') <p>SIA Apotek: {{ $facility['sia'] }}</p> @endif
        </td></tr></table>
    </header>

    <div class="prescription-identity"><h1>RESEP</h1>
    <p>No. Resep: {{ $number }}</p>
    <p>Tanggal: {{ $date }}</p>

    </div>
    <table class="identity-columns"><tr><td class="patient-column"><h2>Pasien</h2>
    <p>Nama: {{ $patient['name'] }}</p>
    <p>No. RM: {{ $patient['number'] }}</p>
    <p>Tanggal Lahir / Umur: {{ $patient['dob'] }} / {{ $patient['age'] }} tahun</p>
    <p>Jenis Kelamin: {{ $patient['sex'] }}</p>
    @if ($patient['weight'] !== null) <p>Berat Badan: {{ $patient['weight'] }} kg</p> @endif

    </td><td class="doctor-column"><h2>Dokter</h2>
    <p>Nama: {{ $doctor['name'] }}</p>
    <p>SIP: {{ $doctor['sip'] }}</p>
    </td></tr></table>
    <div class="divider"></div>

    @if ($items !== [])
        @foreach ($items as $item)
            <div class="medicine print-block ordinary-item">
                @if ($loop->first) <h2>OBAT</h2> @endif
                <p><strong>{{ $loop->iteration }}. {{ $item['name'] }}</strong></p>
                <div class="indent">
                    <p>Jumlah: {{ $item['quantity'] }} {{ $item['unit'] }}</p>
                    <p class="text">DOSIS / SATUAN: {{ \App\View\PrescriptionDose::format($item['dose'], $item['unit']) }}</p>
                    @if (filled($item['instructions'])) <p class="text">Aturan pakai: {{ $item['instructions'] }}</p> @endif
                    @if (filled($item['notes'])) <p class="text">Catatan: {{ $item['notes'] }}</p> @endif
                </div>
            </div>
        @endforeach
    @endif

    @foreach ($compounds as $compound)
        <div class="medicine print-block racikan-block">
            <h2>RACIKAN: {{ $compound['name'] }}</h2>
            <p>Jumlah: {{ \App\View\RacikanPresentation::number($compound['quantity']) }} {{ $compound['unit'] }}</p>
            <p class="composition-heading"><strong>Komposisi per {{ $compound['unit'] }}:</strong></p>
            <ul>
                @foreach ($compound['ingredients'] as $ingredient)
                    <li>
                        @if ($ingredient['clinical'] ?? null)
                            <p class="text"><strong>{{ $ingredient['name'] }}</strong></p>
                            <p class="text">{{ $ingredient['clinical']['dose'] }}/{{ $ingredient['clinical']['output_unit'] }}</p>
                            <p class="text">Kekuatan Obat: {{ $ingredient['clinical']['strength'] }}</p>
                            <p class="text">(setara {{ $ingredient['clinical']['equivalent'] }}/{{ $ingredient['clinical']['output_unit'] }})</p>
                        @else
                            {{ $ingredient['name'] }} — {{ \App\View\RacikanPresentation::number($ingredient['quantity']) }} {{ $ingredient['unit'] }}
                        @endif
                        @if (filled($ingredient['dose']))<p class="text">Catatan Bahan: {{ $ingredient['dose'] }}</p>@endif
                        @if (filled($ingredient['notes'])) <p class="text">Catatan: {{ $ingredient['notes'] }}</p> @endif
                    </li>
                @endforeach
            </ul>
            @if (filled($compound['instructions'])) <p class="text">Aturan pakai: {{ $compound['instructions'] }}</p> @endif
            @if (filled($compound['notes'])) <p class="text">Catatan racikan: {{ $compound['notes'] }}</p> @endif
        </div>
    @endforeach

    <div class="divider"></div>
    @if (filled($notes)) <p class="text">Catatan resep: {{ $notes }}</p> @endif
    <div class="signature print-block">
        <p>Dokter Penulis Resep</p>
        <div class="signature-space"></div>
        <p>____________________________</p>
        <p>{{ $doctor['name'] }}</p>
        <p>SIP: {{ $doctor['sip'] }}</p>
    </div>
</body>
</html>
