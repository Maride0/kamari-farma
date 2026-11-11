<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AdminRegistrationTrendService
{
    public const PERIODS = ['week' => 'Minggu', 'month' => 'Bulan', 'year' => 'Tahun'];

    public function summarize(string $period = 'week'): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : 'week';
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $start = match ($period) {
            'month' => $today->subDays(29),
            'year' => $today->startOfMonth()->subMonths(11),
            default => $today->subDays(6),
        };
        $end = $today->addDay();

        // created_at is the original registration event, in Jakarta wall time.
        // service_date may be a future reservation or the start date of an overnight session.
        // Check-in, queue changes, and linked clinical records must not count the visit again.
        $daily = DB::table('visit_registrations')
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $end->format('Y-m-d H:i:s'))
            ->selectRaw('DATE(created_at) AS registration_date, COUNT(DISTINCT id_registrasi) AS registrations')
            ->groupByRaw('DATE(created_at)')
            ->get();

        $counts = [];
        foreach ($daily as $row) {
            $key = $period === 'year' ? substr($row->registration_date, 0, 7) : $row->registration_date;
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row->registrations;
        }

        $points = [];
        for ($date = $start; $date < $end; $date = $period === 'year' ? $date->addMonth() : $date->addDay()) {
            $key = $date->format($period === 'year' ? 'Y-m' : 'Y-m-d');
            $localized = $date->locale('id');
            $points[] = [
                'date' => $key,
                'label' => $localized->isoFormat($period === 'year' ? 'MMM YY' : 'D MMM'),
                'tooltip' => $localized->isoFormat($period === 'year' ? 'MMMM YYYY' : 'dddd, D MMMM YYYY'),
                'count' => $counts[$key] ?? 0,
            ];
        }

        return [
            'period' => $period,
            'periods' => self::PERIODS,
            'subtitle' => match ($period) {
                'month' => '30 hari terakhir',
                'year' => '12 bulan terakhir',
                default => '7 hari terakhir',
            },
            'points' => $points,
            'total' => array_sum(array_column($points, 'count')),
        ];
    }
}
