<?php

namespace Tests\Feature;

use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\User;
use Database\Seeders\DoctorPracticeScheduleSeeder;
use Database\Seeders\DokterSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DoctorMasterSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeders_create_canonical_users_doctors_and_schedules(): void
    {
        $this->seed([UserSeeder::class, DokterSeeder::class, DoctorPracticeScheduleSeeder::class]);

        $this->assertSame('admin', User::where('email', 'admin@gmail.com')->value('role'));
        $this->assertSame('kasir', User::where('email', 'kasir@gmail.com')->value('role'));
        $this->assertSame('dokter', User::where('email', 'dokter@gmail.com')->value('role'));
        $this->assertSame('dokter', User::where('email', 'raka@gmail.com')->value('role'));
        $this->assertSame('Citra', User::where('email', 'kasir@gmail.com')->value('name'));
        $this->assertSame('dokter', User::where('email', 'alya@gmail.com')->value('role'));

        $this->assertDatabaseHas('dokters', [
            'id_dokter' => 'DKT001',
            'nomor_str' => '3211101123456789',
            'nomor_izin_praktik' => '5032411123456789',
            'spesialisasi' => 'umum',
        ]);
        $this->assertDatabaseHas('dokters', [
            'id_dokter' => 'DKT002',
            'nomor_str' => '3211101987654321',
            'nomor_izin_praktik' => '5032411987654321',
            'spesialisasi' => 'umum',
        ]);

        $this->assertDatabaseHas('dokters', [
            'id_dokter' => 'DKT003',
            'user_id' => User::where('email', 'alya@gmail.com')->value('id'),
            'nomor_str' => '3111100123456789',
            'nomor_izin_praktik' => '503/127/SIP-DU/DPMPTSP/2026',
            'spesialisasi' => 'umum',
            'standard_service_duration_minutes' => 10,
        ]);
        $this->assertDatabaseHas('doctor_practice_schedules', [
            'id_dokter' => 'DKT003', 'weekday' => 1, 'start_time' => '08:00:00', 'end_time' => '11:00:00',
        ]);
        $this->assertSame(1, DoctorPracticeSchedule::where('id_dokter', 'DKT003')->count());
        $this->assertSame(5, DoctorPracticeSchedule::where('id_dokter', 'DKT001')->count());
        $this->assertSame(5, DoctorPracticeSchedule::where('id_dokter', 'DKT002')->count());
        $this->assertSame(2, DoctorPracticeSchedule::where('id_dokter', 'DKT001')->where('weekday', 1)->count());
        $this->assertSame(2, DoctorPracticeSchedule::where('id_dokter', 'DKT002')->where('weekday', 2)->count());
        $this->assertDatabaseHas('doctor_practice_schedules', ['id_dokter' => 'DKT001', 'weekday' => 7, 'start_time' => '10:00:00', 'end_time' => '13:00:00']);
        $this->assertDatabaseHas('doctor_practice_schedules', ['id_dokter' => 'DKT002', 'weekday' => 7, 'start_time' => '11:00:00', 'end_time' => '14:00:00']);
    }

    public function test_doctor_and_schedule_seeders_are_idempotent(): void
    {
        $this->seed([UserSeeder::class, DokterSeeder::class, DoctorPracticeScheduleSeeder::class]);
        $this->seed([UserSeeder::class, DokterSeeder::class, DoctorPracticeScheduleSeeder::class]);

        $this->assertSame(3, Dokter::count());
        $this->assertSame(6, User::count());
        $this->assertSame(11, DoctorPracticeSchedule::count());
        $this->assertSame(1, DoctorPracticeSchedule::where('id_dokter', 'DKT003')->count());
        $this->assertSame(5, DoctorPracticeSchedule::where('id_dokter', 'DKT001')->count());
        $this->assertSame(5, DoctorPracticeSchedule::where('id_dokter', 'DKT002')->count());
    }
}
