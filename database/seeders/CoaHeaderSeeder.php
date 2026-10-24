<?php

namespace Database\Seeders;

use App\Models\CoaHeader;
use Illuminate\Database\Seeder;

class CoaHeaderSeeder extends Seeder
{
    public function run(): void
    {
        foreach (CoaHeader::DEFINITIONS as $code => $header) {
            CoaHeader::updateOrCreate(
                ['code' => (string) $code],
                [
                    'name' => $header['name'],
                    'normal_balance' => $header['normal_balance'],
                ]
            );
        }
    }
}
