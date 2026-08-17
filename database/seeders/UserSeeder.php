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
        $this->seedUser('admin@kamari.test', 'Admin', 'admin');
        $this->seedUser('kasir@kamari.test', 'Kasir', 'kasir');
        $this->seedUser('dokter@kamari.test', 'Dokter', 'dokter');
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
