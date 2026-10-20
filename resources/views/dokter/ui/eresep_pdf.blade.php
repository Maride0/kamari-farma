<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Resep {{ $number }}</title>
    <style>
        @page { margin: 30mm 20mm 20mm; }
        @page :first { margin-top: 20mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #000; line-height: 1.5; }
        header { text-align: center; border-bottom: 1px solid #000; padding-bottom: 12px; }
        h1 { font-size: 16pt; margin: 14px 0 6px; }
        h2 { font-size: 11pt; margin: 14px 0 5px; page-break-after: avoid; break-after: avoid; }
        p { margin: 3px 0; }
        .facility-name { font-size: 14pt; font-weight: bold; }
        .text { white-space: pre-wrap; overflow-wrap: break-word; }
        /* Dompdf may relax avoid for blocks taller than a page; do not use fixed heights or table rows. */
        .print-block { page-break-inside: avoid; break-inside: avoid; }
        .medicine { margin: 12px 0; }
        .composition-heading { page-break-after: avoid; break-after: avoid; }
        p, li { orphans: 2; widows: 2; }
        li { page-break-inside: avoid; break-inside: avoid; }
        .indent { margin-left: 18px; }
        .divider { border-top: 1px solid #000; margin: 16px 0; }
        .signature { margin-top: 30px; text-align: right; page-break-inside: avoid; }
        .signature-space { height: 65px; }
        ul { padding-left: 20px; }
        li { margin-bottom: 5px; }
    </style>
</head>
<body>
    <header class="facility-header">
        @include('shared.reports.facility-logo')
        <div class="facility-name">{{ $facility['name'] }}</div>
        @if ($facility['address'] !== '') <p class="text">{{ $facility['address'] }}</p> @endif
        @if ($facility['phone'] !== '') <p>Telp. Apotek: {{ $facility['phone'] }}</p> @endif
        @if ($facility['sia'] !== '') <p>SIA Apotek: {{ $facility['sia'] }}</p> @endif
    </header>

    <h1>RESEP</h1>
    <p>No. Resep: {{ $number }}</p>
    <p>Tanggal: {{ $date }}</p>

    <h2>Pasien</h2>
    <p>Nama: {{ $patient['name'] }}</p>
    <p>No. RM: {{ $patient['number'] }}</p>
    <p>Tanggal Lahir / Umur: {{ $patient['dob'] }} / {{ $patient['age'] }} tahun</p>
    <p>Jenis Kelamin: {{ $patient['sex'] }}</p>
    @if ($patient['weight'] !== null) <p>Berat Badan: {{ $patient['weight'] }} kg</p> @endif

    <h2>Dokter</h2>
    <p>Nama: {{ $doctor['name'] }}</p>
    <p>SIP: {{ $doctor['sip'] }}</p>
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
            <p>Jumlah: {{ $compound['quantity'] }} {{ $compound['unit'] }}</p>
            <p class="composition-heading"><strong>Komposisi per {{ $compound['unit'] }}:</strong></p>
            <ul>
                @foreach ($compound['ingredients'] as $ingredient)
                    <li>
                        {{ $ingredient['name'] }} — {{ $ingredient['quantity'] }} {{ $ingredient['unit'] }}
                        <p class="text">DOSIS / SATUAN: {{ \App\View\PrescriptionDose::format($ingredient['dose'], $ingredient['unit']) }}</p>
                        @if (filled($ingredient['notes'])) <p class="text">Catatan bahan: {{ $ingredient['notes'] }}</p> @endif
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
