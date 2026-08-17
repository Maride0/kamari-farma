<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\CoaHeader;

class CoaHeaderSeeder extends Seeder
{
    public function run(): void
    {
        $headers = [
            ['code' => '1', 'name' => 'Aset', 'normal_balance' => 'D'],
            ['code' => '2', 'name' => 'Liabilitas', 'normal_balance' => 'K'],
            ['code' => '3', 'name' => 'Ekuitas', 'normal_balance' => 'K'],
            ['code' => '4', 'name' => 'Pendapatan', 'normal_balance' => 'K'],
            ['code' => '5', 'name' => 'Beban', 'normal_balance' => 'D'],
        ];

        foreach ($headers as $header) {
            CoaHeader::updateOrCreate(
                ['code' => $header['code']],
                [
                    'name' => $header['name'],
                    'normal_balance' => $header['normal_balance'],
                ]
            );
        }
    }
}
