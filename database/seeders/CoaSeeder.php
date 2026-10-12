<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Coa;
use App\Models\CoaHeader;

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
                'header_akun' => 'Pendapatan',
            ],
            [
                'kode_akun' => '417',
                'nama_akun' => 'Penjualan Bahan/Alat Medis',
                'tipe' => 'pendapatan',
                'header_akun' => 'Pendapatan',
            ],
            // ===== BASELINE BAB 3 (3 digit only, BINDO) =====
            [
                'kode_akun' => '111',
                'nama_akun' => 'Kas / Bank',
                'tipe' => 'aset',
                'header_akun' => 'Aset Lancar',
            ],
            [
                'kode_akun' => '112',
                'nama_akun' => 'Bank',
                'tipe' => 'aset',
                'header_akun' => 'Aset Lancar',
            ],
            [
                'kode_akun' => '113',
                'nama_akun' => 'Dana QRIS dalam Settlement',
                'tipe' => 'aset',
                'header_akun' => 'Aset Lancar',
            ],
            [
                'kode_akun' => '411',
                'nama_akun' => 'Penjualan Obat',
                'tipe' => 'pendapatan',
                'header_akun' => 'Pendapatan',
            ],
            [
                'kode_akun' => '412',
                'nama_akun' => 'Pendapatan Jasa Konsultasi',
                'tipe' => 'pendapatan',
                'header_akun' => 'Pendapatan',
            ],
            [
                'kode_akun' => '413',
                // 412: jasa dokter/konsultasi, 413: jasa laboratorium.
                'nama_akun' => 'Pendapatan Jasa Laboratorium',
                'tipe' => 'pendapatan',
                'header_akun' => 'Pendapatan',
            ],
            [
                'kode_akun' => '414',
                'nama_akun' => 'Potongan Penjualan',
                'tipe' => 'pendapatan',
                'header_akun' => 'Pendapatan',
                'normal_balance_override' => 'D',
            ],
            [
                'kode_akun' => '213',
                'nama_akun' => 'PPN Keluaran',
                'tipe' => 'kewajiban',
                'header_akun' => 'Kewajiban',
            ],
            [
                'kode_akun' => '212',
                'nama_akun' => 'Utang Jasa Dokter',
                'tipe' => 'kewajiban',
                'header_akun' => 'Kewajiban',
            ],
            [
                'kode_akun' => '511',
                'nama_akun' => 'Beban Komisi Dokter',
                'tipe' => 'beban',
                'header_akun' => 'Beban',
            ],
            [
                'kode_akun' => '521',
                'nama_akun' => 'Beban MDR QRIS',
                'tipe' => 'beban',
                'header_akun' => 'Beban',
            ],
        ];

        foreach ($coas as $coa) {
            $headerId = null;
            $headerName = $coa['header_akun'] ?? null;
            if ($headerName) {
                $headerId = CoaHeader::where('name', $headerName)->value('id');
            }

            Coa::updateOrCreate(
                ['kode_akun' => $coa['kode_akun']],
                [
                    'nama_akun'   => $coa['nama_akun'],
                    'tipe'        => $coa['tipe'],
                    'header_akun' => $coa['header_akun'],
                    'header_id'   => $headerId,
                    'normal_balance_override' => $coa['normal_balance_override'] ?? null,
                ]
            );
        }
    }
}
