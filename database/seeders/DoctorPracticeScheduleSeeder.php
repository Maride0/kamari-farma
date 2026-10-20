<?php

namespace Database\Seeders;

use App\Models\Dokter;
use Illuminate\Database\Seeder;

class DoctorPracticeScheduleSeeder extends Seeder
{
    public function run(): void
    {
        $schedules = [
            'DKT001' => [
                [1, '09:00:00', '12:00:00'],
                [1, '16:00:00', '19:00:00'],
                [3, '13:00:00', '16:00:00'],
                [5, '09:00:00', '12:00:00'],
                [7, '10:00:00', '13:00:00'],
            ],
            'DKT002' => [
                [2, '10:00:00', '13:00:00'],
                [2, '17:00:00', '20:00:00'],
                [4, '14:00:00', '17:00:00'],
                [6, '09:00:00', '11:00:00'],
                [7, '11:00:00', '14:00:00'],
            ],
            'DKT003' => [
                [1, '08:00:00', '11:00:00'],
            ],
        ];

        foreach ($schedules as $doctorId => $intervals) {
            $doctor = Dokter::whereKey($doctorId)->first();
            if (! $doctor) {
                continue;
            }

            foreach ($intervals as [$weekday, $start, $end]) {
                $doctor->practiceSchedules()->updateOrCreate(
                    [
                        'weekday' => $weekday,
                        'start_time' => $start,
                        'end_time' => $end,
                    ],
                    []
                );
            }
        }
    }
}
