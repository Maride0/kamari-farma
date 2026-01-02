<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'admin@kamari.test'],
            [
                'name' => 'Admin',
                'password' => Hash::make('password'),
                'role' => 'admin',
                'status' => 'active',
            ]
        );

        User::updateOrCreate(
            ['email' => 'kasir@kamari.test'],
            [
                'name' => 'Kasir',
                'password' => Hash::make('password'),
                'role' => 'kasir',
                'status' => 'active',
            ]
        );

        User::updateOrCreate(
            ['email' => 'dokter@kamari.test'],
            [
                'name' => 'Dokter',
                'password' => Hash::make('password'),
                'role' => 'dokter',
                'status' => 'active',
            ]
        );
    }
}
