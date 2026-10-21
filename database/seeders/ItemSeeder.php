<?php

namespace Database\Seeders;

use App\Models\Coa;
use App\Models\Item;
use App\Services\MedicalTreatmentRevenueService;
use App\Services\LaboratoryRevenueService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ItemSeeder extends Seeder
{
    public function run(): void
    {
        $requiredCodes = ['411', '412', MedicalTreatmentRevenueService::ACCOUNT, LaboratoryRevenueService::ACCOUNT, '417'];
        $existingCodes = Coa::whereIn('kode_akun', $requiredCodes)->pluck('kode_akun')->all();
        $missingCodes = array_values(array_diff($requiredCodes, $existingCodes));

        if ($missingCodes !== []) {
            $missing = implode(', ', $missingCodes);
            throw new RuntimeException("COA baseline missing ({$missing}). Jalankan CoaSeeder terlebih dahulu.");
        }

        $hasStokColumn = Schema::hasColumn('items', 'stok');

        $seedItems = [
            ['nama' => 'BUF ACOMB IOB CREAM ISI 5 GRAM TUBE', 'harga' => 45352, 'tipe' => 'obat'],
            ['nama' => 'DEXTEEM PLUS BOX 100 TABLET', 'harga' => 45352, 'tipe' => 'obat'],
            ['nama' => 'SHEN NONG SHI FOUR SEASON MEDICATED OIL 40 ML', 'harga' => 35148, 'tipe' => 'obat', 'satuan' => 'botol'],
            ['nama' => 'DRAMAMINE 50 MG STRIP 10 TABLET', 'harga' => 32880, 'tipe' => 'obat'],
            ['nama' => 'CAP TAWON MINYAK GOSOK CC 20 ML', 'harga' => 30613, 'tipe' => 'obat'],
            ['nama' => 'ATORVASTATIN CALCIUM TRIHYDRATE OGB DEXA MEDICA', 'harga' => 28345, 'tipe' => 'obat', 'satuan' => 'tablet'],
            ['nama' => 'CAP LANG MINYAK KAYU PUTIH 60 ML', 'harga' => 27212, 'tipe' => 'obat'],
            ['nama' => 'GLUCOPHAGE 500 MG BLISTER 10 TABLET', 'harga' => 26078, 'tipe' => 'obat'],
            ['nama' => 'ARDIUM 500 MG STRIP 15 TABLET', 'harga' => 229592, 'tipe' => 'obat'],
            ['nama' => 'CATAFLAM 50 MG BLISTER 10 TABLET', 'harga' => 102041, 'tipe' => 'obat'],
            ['nama' => 'FLUIMUCIL 200 MG STRIP 10 KAPSUL', 'harga' => 102041, 'tipe' => 'obat'],
            ['nama' => 'CAP TAWON MINYAK GOSOK FF 90 ML', 'harga' => 96373, 'tipe' => 'obat'],
            ['nama' => 'ETORICOXIB INTERBAT 90 MG TABLET', 'harga' => 90703, 'tipe' => 'obat'],
            ['nama' => 'CAP LANG MINYAK KAYU PUTIH 210 ML', 'harga' => 87302, 'tipe' => 'obat'],
            ['nama' => 'AMINORAL STRIP ISI 10 TABLET', 'harga' => 68028, 'tipe' => 'obat'],
            ['nama' => 'CAP TAWON MINYAK GOSOK EE 60 ML', 'harga' => 63493, 'tipe' => 'obat'],
            ['nama' => 'AMBROXOL HCL TRIMAN 30 MG STRIP 10 TABLET', 'harga' => 5669, 'tipe' => 'obat'],
            ['nama' => 'DOMPERIDONE HEXPHARM 10 MG TABLET', 'harga' => 5669, 'tipe' => 'obat'],
            ['nama' => 'ALLOPURINOL HEXPHARM 100 MG STRIP 10 TABLET', 'harga' => 5669, 'tipe' => 'obat'],
            ['nama' => 'AMLODIPINE HEXPHARM 5 MG STRIP 10 TABLET', 'harga' => 5669, 'tipe' => 'obat'],
            ['nama' => 'BISOPROLOL FUMARATE OGB DEXA MEDICA 5 MG', 'harga' => 5669, 'tipe' => 'obat', 'satuan' => 'tablet'],
            ['nama' => 'ANASTAN FORTE STRIP 10 TABLET', 'harga' => 9071, 'tipe' => 'obat'],
            ['nama' => 'FARSIFEN PLUS STRIP 10 KAPLET', 'harga' => 7937, 'tipe' => 'obat'],
            ['nama' => 'CO-AMOXICLAV MEPROFARM 125/500 MG', 'harga' => 6803, 'tipe' => 'obat', 'satuan' => 'tablet'],
            ['nama' => 'AMOXICILLIN HEXPHARM 500 MG STRIP 10 KAPLET', 'harga' => 11339, 'tipe' => 'obat'],
            ['nama' => 'CIPROFLOXACIN HEXPHARM 500 MG STRIP', 'harga' => 11339, 'tipe' => 'obat', 'satuan' => 'tablet'],
            ['nama' => 'ACICLOVIR HEXPHARM 400 MG STRIP 10 TABLET', 'harga' => 11339, 'tipe' => 'obat'],
            ['nama' => 'CANDESARTAN CILEXETIL OGB DEXA MEDICA 16 MG', 'harga' => 18141, 'tipe' => 'obat', 'satuan' => 'tablet'],
            ['nama' => 'GABAPENTIN OGB DEXA MEDICA 300 MG STRIP 10', 'harga' => 24943, 'tipe' => 'obat', 'satuan' => 'kapsul'],
            ['nama' => 'CEFADROXIL HEXPHARM JAYA 500 MG KAPSUL', 'harga' => 22676, 'tipe' => 'obat'],
            ['nama' => 'DRAGON MINYAK SEREH 60 ML', 'harga' => 19842, 'tipe' => 'obat'],
            ['nama' => 'EPEXOL 30 MG STRIP 10 TABLET', 'harga' => 14740, 'tipe' => 'obat'],
            ['nama' => 'YUSIMOX 125 MG/5 ML DRY SYRUP 60 ML BOTOL', 'harga' => 13606, 'tipe' => 'obat'],
            ['nama' => 'ASPILLETS 80 MG STRIP 10 TABLET', 'harga' => 13606, 'tipe' => 'obat'],
            ['nama' => 'EPRISONE MEDIKON 50 MG TABLET', 'harga' => 1701, 'tipe' => 'obat'],
            ['nama' => 'DEXAMETHASONE HARSEN 0.75 MG KAPLET', 'harga' => 454, 'tipe' => 'obat'],
            ['nama' => 'ALLERON 4 MG STRIP 10 TABLET', 'harga' => 3402, 'tipe' => 'obat'],
            ['nama' => 'FUROSEMIDE YARINDO 40 MG TABLET', 'harga' => 567, 'tipe' => 'obat'],
            // Canonical demo medicines, mirrored from the configured Item master.
            ['nama' => 'PARACETAMOL 500 MG TABLET', 'harga' => 1000, 'tipe' => 'obat', 'satuan' => 'tablet', 'stok' => 50],
            ['nama' => 'CTM', 'harga' => 500, 'tipe' => 'obat', 'satuan' => 'tablet'],
            ['nama' => 'KONSULTASI DOKTER', 'harga' => 200000, 'tipe' => 'jasa'],
            ['nama' => 'TINDAKAN: NEBULIZER', 'harga' => 35000, 'tipe' => 'jasa'],
            ['nama' => 'TINDAKAN: RAWAT LUKA', 'harga' => 50000, 'tipe' => 'jasa'],
            ['nama' => 'TINDAKAN: SUNTIK IM', 'harga' => 25000, 'tipe' => 'jasa'],
            ['nama' => 'LAB: CEK GULA DARAH', 'harga' => 20000, 'tipe' => 'jasa'],
            ['nama' => 'LAB: CEK KOLESTEROL', 'harga' => 30000, 'tipe' => 'jasa'],
            ['nama' => 'LAB: CEK ASAM URAT', 'harga' => 30000, 'tipe' => 'jasa'],
            ['nama' => 'IMUNISASI: VAKSIN ANAK', 'harga' => 75000, 'tipe' => 'jasa'],
            ['nama' => 'IMUNISASI: VAKSIN DEWASA', 'harga' => 125000, 'tipe' => 'jasa'],
            // ITM001–ITM004: approved identities, prices and one-to-one units.
            ['nama' => 'Masker Nebulizer Dewasa', 'harga' => 15000, 'tipe' => 'lainnya', 'satuan' => 'pcs'],
            ['nama' => 'Spuit 3 mL', 'harga' => 3000, 'tipe' => 'lainnya', 'satuan' => 'pcs'],
            ['nama' => 'Kasa Steril', 'harga' => 3000, 'tipe' => 'lainnya', 'satuan' => 'pcs'],
            ['nama' => 'Sarung Tangan Medis', 'harga' => 1500, 'tipe' => 'lainnya', 'satuan' => 'pasang'],
        ];

        $counters = ['obat' => 0, 'jasa' => 0, 'lainnya' => 0];

        // These package-labelled medicines have an approved package-level
        // selling unit. Prices and stock quantities remain unchanged.
        $approvedDefaultUnits = [
            'OBT005' => 'botol',
            'OBT007' => 'botol',
            'OBT004' => 'strip',
            'OBT009' => 'strip',
            'OBT010' => 'blister',
            'OBT011' => 'strip',
            'OBT015' => 'strip',
            'OBT017' => 'strip',
            'OBT019' => 'strip',
            'OBT020' => 'strip',
            'OBT023' => 'strip',
            'OBT025' => 'strip',
            'OBT027' => 'strip',
            'OBT032' => 'strip',
            'OBT037' => 'strip',
            'OBT012' => 'botol',
            'OBT014' => 'botol',
            'OBT016' => 'botol',
            'OBT031' => 'botol',
        ];

        $classification = app(MedicalTreatmentRevenueService::class);
        $laboratory = app(LaboratoryRevenueService::class);
        foreach ($seedItems as $item) {
            $tipe = $item['tipe'];
            $counters[$tipe]++;
            $idItem = $this->formatId($tipe, $counters[$tipe]);
            $kodeAkun = $this->resolveKodeAkun($tipe);
            if ($tipe === 'jasa' && (MedicalTreatmentRevenueService::ITEMS[$idItem] ?? null) === $item['nama']) {
                $kodeAkun = MedicalTreatmentRevenueService::ACCOUNT;
            }
            if ($tipe === 'jasa' && (LaboratoryRevenueService::ITEMS[$idItem] ?? null) === $item['nama']) {
                $kodeAkun = LaboratoryRevenueService::ACCOUNT;
            }
            $existing = Item::find($idItem);
            if ($existing && isset(LaboratoryRevenueService::ITEMS[$idItem])
                && ! $laboratory->isKnownLaboratory($existing)) {
                continue; // Never overwrite a reused laboratory identity.
            }
            if ($existing && isset(MedicalTreatmentRevenueService::ITEMS[$idItem])
                && ! $classification->isKnownTreatment($existing)) {
                // A reused identity must not become a treatment merely by re-seeding.
                continue;
            }
            if ($existing?->tipe_item === 'jasa') {
                // Preserve custom accounts; only canonical treatment/lab masters
                // still on the legacy consultation account are reclassified.
                $kodeAkun = $classification->isKnownTreatment($existing) && $existing->kode_akun_pendapatan === '412'
                    ? MedicalTreatmentRevenueService::ACCOUNT : $existing->kode_akun_pendapatan;
                if ($laboratory->isKnownLaboratory($existing) && $existing->kode_akun_pendapatan === '412') {
                    $kodeAkun = LaboratoryRevenueService::ACCOUNT;
                }
            }

            $payload = [
                'nama_item' => $item['nama'],
                'tipe_item' => $tipe,
                'satuan' => $item['satuan'] ?? $approvedDefaultUnits[$idItem] ?? $this->inferSatuan($item['nama']),
                'harga_default' => (int) $item['harga'],
                'kode_akun_pendapatan' => $kodeAkun,
                'is_active' => true,
            ];

            if ($hasStokColumn) {
                $payload['stok'] = $item['stok'] ?? $this->defaultStok($tipe, $item['nama']);
            }

            Item::updateOrCreate(
                ['id_item' => $idItem],
                $payload
            );
        }
    }

    private function resolveKodeAkun(string $tipe): string
    {
        if ($tipe === 'jasa') {
            return '412';
        }

        return $tipe === 'lainnya' ? '417' : '411';
    }

    private function defaultStok(string $tipe, string $name): int
    {
        if ($tipe === 'obat' && $this->isTabletBase($name)) {
            return 500;
        }

        return match ($tipe) {
            'obat' => 50,
            'jasa' => 0,
            'lainnya' => 20,
            default => 0,
        };
    }

    private function isTabletBase(string $name): bool
    {
        $upper = strtoupper($name);

        return str_contains($upper, 'TABLET') || preg_match('/\bTAB\b/', $upper) === 1;
    }

    private function formatId(string $tipe, int $index): string
    {
        $prefix = match ($tipe) {
            'jasa' => 'JSA',
            'lainnya' => 'ITM',
            default => 'OBT',
        };

        return $prefix . str_pad((string) $index, 3, '0', STR_PAD_LEFT);
    }

    private function inferSatuan(string $name): ?string
    {
        $upper = strtoupper($name);

        if (str_contains($upper, 'TABLET') || str_contains($upper, ' TAB')) {
            return 'tablet';
        }
        if (str_contains($upper, 'KAPSUL')) {
            return 'kapsul';
        }
        if (str_contains($upper, 'KAPLET')) {
            return 'kaplet';
        }
        if (str_contains($upper, 'BOTOL')) {
            return 'botol';
        }
        if (str_contains($upper, 'TUBE')) {
            return 'tube';
        }
        if (str_contains($upper, ' ML')) {
            return 'ml';
        }

        return null;
    }
}
