<?php

namespace Database\Seeders;

use App\Models\Satuan;
use Illuminate\Database\Seeder;

class SatuanSeeder extends Seeder
{
    public function run(): void
    {
        $units = [
            ['kode' => 'tablet', 'nama' => 'Tablet'],
            ['kode' => 'strip', 'nama' => 'Strip'],
            ['kode' => 'blister', 'nama' => 'Blister'],
            ['kode' => 'box', 'nama' => 'Box'],
            ['kode' => 'kapsul', 'nama' => 'Kapsul'],
            ['kode' => 'kaplet', 'nama' => 'Kaplet'],
            ['kode' => 'botol', 'nama' => 'Botol'],
            ['kode' => 'tube', 'nama' => 'Tube'],
            ['kode' => 'ml', 'nama' => 'Mililiter'],
            ['kode' => 'unit', 'nama' => 'Unit'],
            ['kode' => 'pcs', 'nama' => 'Pcs'],
            ['kode' => 'pasang', 'nama' => 'Pasang'],
            ['kode' => 'lembar', 'nama' => 'Lembar'],
            ['kode' => 'layanan', 'nama' => 'Layanan'],
            ['kode' => 'jasa', 'nama' => 'Jasa'],
        ];

        foreach ($units as $unit) {
            Satuan::updateOrCreate(
                ['kode' => $unit['kode']],
                ['nama' => $unit['nama']]
            );
        }
    }
}
