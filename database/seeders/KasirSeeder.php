<?php

namespace Database\Seeders;

use App\Models\Kasir;
use App\Models\User;
use Illuminate\Database\Seeder;

class KasirSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::where('email', 'kasir@gmail.com')->where('role', 'kasir')->firstOrFail();
        Kasir::firstOrCreate(['user_id' => $user->id], [
            'id_kasir' => 'KSRU'.str_pad((string) $user->id, 16, '0', STR_PAD_LEFT),
            'shift_jaga' => 1,
        ]);
    }
}
