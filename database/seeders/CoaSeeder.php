<?php

namespace Database\Seeders;

use App\Models\Coa;
use App\Models\CoaHeader;
use Illuminate\Database\Seeder;

class CoaSeeder extends Seeder
{
    public function run(): void
    {
        $material = Coa::find('417');
        if ($material && ($material->nama_akun !== 'Penjualan Bahan/Alat Medis' || $material->tipe !== 'pendapatan')) {
            throw new \RuntimeException('Kode akun 417 sudah digunakan untuk akun lain.');
        }
        $treatment = Coa::find('418');
        if ($treatment && ($treatment->nama_akun !== 'Pendapatan Tindakan Medis'
            || $treatment->tipe !== 'pendapatan' || $treatment->status !== 'aktif')) {
            throw new \RuntimeException('Kode akun 418 sudah digunakan untuk akun lain atau tidak aktif.');
        }

        $coas = [
            [
                'kode_akun' => '418',
                'nama_akun' => 'Pendapatan Tindakan Medis',
                'tipe' => 'pendapatan',
            ],
            [
                'kode_akun' => '417',
                'nama_akun' => 'Penjualan Bahan/Alat Medis',
                'tipe' => 'pendapatan',
            ],
            // ===== BASELINE BAB 3 (3 digit only, BINDO) =====
            [
                'kode_akun' => '111',
                'nama_akun' => 'Kas / Bank',
                'tipe' => 'aset',
            ],
            [
                'kode_akun' => '112',
                'nama_akun' => 'Bank',
                'tipe' => 'aset',
            ],
            [
                'kode_akun' => '113',
                'nama_akun' => 'Dana QRIS dalam Settlement',
                'tipe' => 'aset',
            ],
            [
                'kode_akun' => '411',
                'nama_akun' => 'Penjualan Obat',
                'tipe' => 'pendapatan',
            ],
            [
                'kode_akun' => '412',
                'nama_akun' => 'Pendapatan Jasa Konsultasi',
                'tipe' => 'pendapatan',
            ],
            [
                'kode_akun' => '413',
                // 412: jasa dokter/konsultasi, 413: jasa laboratorium.
                'nama_akun' => 'Pendapatan Jasa Laboratorium',
                'tipe' => 'pendapatan',
            ],
            [
                'kode_akun' => '414',
                'nama_akun' => 'Potongan Penjualan',
                'tipe' => 'pendapatan',
                'normal_balance_override' => 'D',
            ],
            [
                'kode_akun' => '213',
                'nama_akun' => 'PPN Keluaran',
                'tipe' => 'kewajiban',
            ],
            [
                'kode_akun' => '212',
                'nama_akun' => 'Utang Jasa Dokter',
                'tipe' => 'kewajiban',
            ],
            [
                'kode_akun' => '511',
                'nama_akun' => 'Beban Komisi Dokter',
                'tipe' => 'beban',
            ],
            [
                'kode_akun' => '521',
                'nama_akun' => 'Beban MDR QRIS',
                'tipe' => 'beban',
            ],
        ];

        foreach ($coas as $coa) {
            $headerCode = CoaHeader::CANONICAL_HEADERS[$coa['kode_akun']];
            $header = CoaHeader::where('code', $headerCode)->first();

            Coa::updateOrCreate(
                ['kode_akun' => $coa['kode_akun']],
                [
                    'nama_akun' => $coa['nama_akun'],
                    'tipe' => $coa['tipe'],
                    'header_akun' => $header?->name ?? CoaHeader::DEFINITIONS[$headerCode]['name'],
                    'header_id' => $header?->id,
                    'normal_balance_override' => $coa['normal_balance_override'] ?? null,
                ]
            );
        }
    }
}
