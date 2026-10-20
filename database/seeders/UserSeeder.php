<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedUser('admin@gmail.com', 'Salma', 'admin');
        $this->seedUser('kasir@gmail.com', 'Citra', 'kasir');
        $this->seedUser('dokter@gmail.com', 'dr. M. Ario Bagus Baskoro', 'dokter');
        $this->seedUser('raka@gmail.com', 'dr. Raka Pratama', 'dokter');
        $this->seedUser('alya@gmail.com', 'dr. Alya Maheswari', 'dokter');
        $this->seedUser('apoteker@gmail.com', 'apt. Septa Rahmadini, S. Farm', 'apoteker');
    }

    private function seedUser(string $email, string $name, string $role): void
    {
        $payload = [
            'name' => $name,
            'password' => Hash::make('password'),
        ];

        if (Schema::hasColumn('users', 'role')) {
            $payload['role'] = $role;
        }

        if (Schema::hasColumn('users', 'status')) {
            $payload['status'] = 'active';
        }

        User::updateOrCreate(['email' => $email], $payload);
    }
}
