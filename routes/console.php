<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use App\Models\Coa;
use App\Models\CoaHeader;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('coa:backfill-headers', function () {
    if (! Schema::hasTable('coa_headers') || ! Schema::hasColumn('coas', 'header_id')) {
        $this->error('Tabel coa_headers atau kolom header_id belum tersedia. Jalankan migrasi terlebih dahulu.');
        return;
    }

    $headers = CoaHeader::query()->get()->keyBy('code');
    if ($headers->isEmpty()) {
        $this->error('Data header akun kosong. Jalankan CoaHeaderSeeder terlebih dahulu.');
        return;
    }

    $mapByKeyword = [
        'aset' => '1',
        'kewajiban' => '2',
        'liabilitas' => '2',
        'utang' => '2',
        'ekuitas' => '3',
        'modal' => '3',
        'pendapatan' => '4',
        'beban' => '5',
        'biaya' => '5',
    ];

    $mapByType = [
        'aset' => '1',
        'kewajiban' => '2',
        'ekuitas' => '3',
        'pendapatan' => '4',
        'beban' => '5',
    ];

    $updated = 0;

    $coas = Coa::query()->whereNull('header_id')->get();
    foreach ($coas as $coa) {
        $targetCode = null;
        $headerAkun = strtolower(trim((string) $coa->header_akun));
        if ($headerAkun !== '') {
            foreach ($mapByKeyword as $keyword => $code) {
                if (str_contains($headerAkun, $keyword)) {
                    $targetCode = $code;
                    break;
                }
            }
        }

        if (! $targetCode) {
            $prefix = substr((string) $coa->kode_akun, 0, 1);
            if (ctype_digit($prefix) && isset($headers[$prefix])) {
                $targetCode = $prefix;
            }
        }

        if (! $targetCode && $coa->tipe) {
            $targetCode = $mapByType[$coa->tipe] ?? null;
        }

        $header = $targetCode ? ($headers[$targetCode] ?? null) : null;
        if (! $header) {
            continue;
        }

        $updates = ['header_id' => $header->id];
        if (! $coa->header_akun) {
            $updates['header_akun'] = $header->name;
        }

        $coa->fill($updates);
        $coa->save();
        $updated++;
    }

    $this->info("Header akun diperbarui untuk {$updated} COA.");
})->purpose('Backfill header_id pada COA berdasarkan kode atau header_akun.');
