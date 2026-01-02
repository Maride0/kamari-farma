<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Coa;

class CoaSeeder extends Seeder
{
    public function run(): void
    {
        $coas = [
            // ===== ASSET =====
            [
                'kode_akun' => '1100',
                'nama_akun' => 'Kas',
                'tipe' => 'asset',
                'header_akun' => 'Aset Lancar',
            ],
            [
                'kode_akun' => '1101',
                'nama_akun' => 'Piutang Usaha (AR)',
                'tipe' => 'asset',
                'header_akun' => 'Aset Lancar',
            ],
            [
                'kode_akun' => '1110',
                'nama_akun' => 'Bank',
                'tipe' => 'asset',
                'header_akun' => 'Aset Lancar',
            ],
            [
                'kode_akun' => '1130',
                'nama_akun' => 'Incoming Cash / Clearing QRIS',
                'tipe' => 'asset',
                'header_akun' => 'Aset Lancar',
            ],

            // ===== LIABILITY =====
            [
                'kode_akun' => '2102',
                'nama_akun' => 'PPN Keluaran',
                'tipe' => 'liability',
                'header_akun' => 'Kewajiban',
            ],

            // ===== EXPENSE =====
            [
                'kode_akun' => '6105',
                'nama_akun' => 'Beban MDR',
                'tipe' => 'expense',
                'header_akun' => 'Beban Operasional',
            ],

            // ===== REVENUE =====
            [
                'kode_akun' => '4101',
                'nama_akun' => 'Pendapatan Obat',
                'tipe' => 'revenue',
                'header_akun' => 'Pendapatan',
            ],
            [
                'kode_akun' => '4102',
                'nama_akun' => 'Pendapatan Jasa Dokter',
                'tipe' => 'revenue',
                'header_akun' => 'Pendapatan',
            ],
        ];

        foreach ($coas as $coa) {
            Coa::updateOrCreate(
                ['kode_akun' => $coa['kode_akun']],
                [
                    'nama_akun' => $coa['nama_akun'],
                    'tipe' => $coa['tipe'],
                    'header_akun' => $coa['header_akun'],
                ]
            );
        }
    }
}
