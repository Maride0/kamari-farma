<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            UserSeeder::class,
            DokterSeeder::class,
            CoaSeeder::class,
            ItemSeeder::class,
            // Nanti kalau sudah ada:
            // DokterSeeder::class,
            // KasirSeeder::class,
        ]);
    }
}
