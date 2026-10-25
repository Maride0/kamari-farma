<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AdminDashboardAnalyticsService
{
    public function dashboardData(): array
    {
        $today = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->startOfDay();
        $salesStart = $today->subDays(6);
        $salesEnd = $today->addDay();
        $monthStart = $today->startOfMonth();
        $nextMonth = $monthStart->addMonth();

        return [
            'salesTrend' => $this->salesTrend($salesStart, $salesEnd),
            'consultationsByDoctor' => $this->consultationsByDoctor($monthStart, $nextMonth),
        ];
    }

    private function salesTrend(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $payments = DB::table('pembayarans as p')
            ->whereNotNull('p.tgl_pembayaran')
            ->where('p.tgl_pembayaran', '>=', $start->format('Y-m-d H:i:s'))
            ->where('p.tgl_pembayaran', '<', $end->format('Y-m-d H:i:s'))
            ->where(function ($successful): void {
                $successful->where(function ($cash): void {
                    $cash->where('p.metode_pembayaran', 'cash')
                        ->where('p.status_pembayaran', 'paid_by_customer');
                })->orWhere(function ($qris): void {
                    $qris->where('p.metode_pembayaran', 'qris')
                        ->whereIn('p.status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                });
            })
            ->whereNotExists(function ($newer): void {
                $newer->selectRaw('1')
                    ->from('pembayarans as newer')
                    ->whereColumn('newer.id_transaksi', 'p.id_transaksi')
                    ->whereNotNull('newer.tgl_pembayaran')
                    ->where(function ($successful): void {
                        $successful->where(function ($cash): void {
                            $cash->where('newer.metode_pembayaran', 'cash')
                                ->where('newer.status_pembayaran', 'paid_by_customer');
                        })->orWhere(function ($qris): void {
                            $qris->where('newer.metode_pembayaran', 'qris')
                                ->whereIn('newer.status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                        });
                    })
                    ->where(function ($later): void {
                        $later->whereColumn('newer.tgl_pembayaran', '>', 'p.tgl_pembayaran')
                            ->orWhere(function ($sameTime): void {
                                $sameTime->whereColumn('newer.tgl_pembayaran', '=', 'p.tgl_pembayaran')
                                    ->whereColumn('newer.created_at', '>', 'p.created_at');
                            })
                            ->orWhere(function ($sameCreation): void {
                                $sameCreation->whereColumn('newer.tgl_pembayaran', '=', 'p.tgl_pembayaran')
                                    ->whereColumn('newer.created_at', '=', 'p.created_at')
                                    ->whereColumn('newer.id_pembayaran', '>', 'p.id_pembayaran');
                            });
                    });
            })
            ->selectRaw('DATE(p.tgl_pembayaran) AS payment_date, SUM(p.gross_amount) AS total')
            ->groupByRaw('DATE(p.tgl_pembayaran)')
            ->pluck('total', 'payment_date');

        $days = [];
        for ($date = $start; $date < $end; $date = $date->addDay()) {
            $key = $date->toDateString();
            $days[] = [
                'date' => $key,
                'amount' => (int) ($payments[$key] ?? 0),
            ];
        }

        return $days;
    }

    private function consultationsByDoctor(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return DB::table('rmes')
            ->join('dokters', 'dokters.id_dokter', '=', 'rmes.id_dokter')
            ->join('users', 'users.id', '=', 'dokters.user_id')
            ->where('rmes.status_rme', 'final')
            ->whereNotNull('rmes.id_dokter')
            ->where('rmes.tgl_kunjungan', '>=', $start->toDateString())
            ->where('rmes.tgl_kunjungan', '<', $end->toDateString())
            ->select('dokters.id_dokter', 'users.name as doctor_name')
            ->selectRaw('COUNT(rmes.id_rme) AS consultation_count')
            ->groupBy('dokters.id_dokter', 'users.name')
            ->orderByDesc('consultation_count')
            ->orderBy('users.name')
            ->get()
            ->map(fn ($row) => [
                'doctor_id' => $row->id_dokter,
                'doctor_name' => $row->doctor_name,
                'count' => (int) $row->consultation_count,
            ])
            ->all();
    }
}
