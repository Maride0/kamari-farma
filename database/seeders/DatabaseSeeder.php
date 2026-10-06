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
            DoctorPracticeScheduleSeeder::class,
            CoaHeaderSeeder::class,
            CoaSeeder::class,
            ItemSeeder::class,
            SatuanSeeder::class,
            ItemUnitSeeder::class,
            Icd10CodeSeeder::class,
            PasienSeeder::class,
            SettingSeeder::class,
            RacikanPosMasterSeeder::class,
            // Nanti kalau sudah ada:
            // KasirSeeder::class,
        ]);
    }
}
