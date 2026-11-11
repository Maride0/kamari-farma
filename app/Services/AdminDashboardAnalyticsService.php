<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class AdminDashboardAnalyticsService
{
    public function dashboardData(string $registrationPeriod = 'week'): array
    {
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $salesStart = $today->subDays(6);
        $salesEnd = $today->addDay();
        $monthStart = $today->startOfMonth();
        $nextMonth = $monthStart->addMonth();
        $revenue = app(AdminRevenueAnalyticsService::class)->summarize($this->canonicalPayments($salesStart, $salesEnd), $salesStart, $salesEnd);

        return [
            'registrationTrend' => app(AdminRegistrationTrendService::class)->summarize($registrationPeriod),
            'consultationsByDoctor' => $this->consultationsByDoctor($monthStart, $nextMonth),
            'revenueAnalytics' => $revenue,
            'dashboardRevenue' => app(AdminDashboardRevenuePresenter::class)->present($revenue),
        ];
    }

    /** One successful payment per transaction; missing creation times sort before known times.
     * Payment DATETIME values are business wall time in Asia/Jakarta, as stored by PaymentService.
     * Newer successful attempts are considered globally, including outside the requested range.
     */
    public function canonicalPayments(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return app(CanonicalSuccessfulPayments::class)->query()
            ->where('p.tgl_pembayaran', '>=', $start->format('Y-m-d H:i:s'))
            ->where('p.tgl_pembayaran', '<', $end->format('Y-m-d H:i:s'));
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
