<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminRegistrationTrendService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminRevenueSchema;
use Tests\TestCase;

class AdminRegistrationTrendTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AdminRevenueSchema::create();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-11-09 00:15:00', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
    }

    public function test_week_counts_registration_events_once_including_future_reservations_and_overnight_walk_ins(): void
    {
        $this->registration('BEFORE', '2026-11-02 23:59:59');
        $this->registration('RESERVATION', '2026-11-03 00:00:00', [
            'service_date' => '2026-12-01', 'source' => 'reservation',
            'reserved_at' => '2026-11-03 00:00:00', 'checked_in_at' => '2026-12-01 09:00:00',
        ]);
        $this->registration('OVERNIGHT', '2026-11-09 00:10:00', [
            'service_date' => '2026-11-08', 'source' => 'walk_in',
            'session_start_at' => '2026-11-08 22:00:00', 'session_end_at' => '2026-11-09 02:00:00',
            'checked_in_at' => '2026-11-09 00:10:00',
        ]);
        $this->registration('SAME-PATIENT', '2026-11-09 00:11:00', ['source' => 'walk_in']);
        $this->registration('END', '2026-11-09 23:59:59');
        $this->registration('AFTER', '2026-11-10 00:00:00');
        $before = DB::table('visit_registrations')->get()->toJson();
        $trend = $this->trend('week');
        $this->assertSame(['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-07', '2026-11-08', '2026-11-09'], array_column($trend['points'], 'date'));
        $this->assertSame([1, 0, 0, 0, 0, 0, 3], array_column($trend['points'], 'count'));
        $this->assertSame(4, $trend['total']);
        $this->assertSame($before, DB::table('visit_registrations')->get()->toJson());
    }

    public function test_month_is_thirty_calendar_days_with_both_boundaries_and_zero_days(): void
    {
        $this->registration('BEFORE', '2026-10-10 23:59:59');
        $this->registration('FIRST', '2026-10-11 00:00:00');
        $this->registration('MIDDLE', '2026-10-20 09:30:00');
        $this->registration('LAST', '2026-11-09 23:59:59');
        $this->registration('AFTER', '2026-11-10 00:00:00');
        $trend = $this->trend('month');
        $this->assertCount(30, $trend['points']);
        $this->assertSame('2026-10-11', $trend['points'][0]['date']);
        $this->assertSame('2026-11-09', $trend['points'][29]['date']);
        $this->assertSame(3, $trend['total']);
        $this->assertCount(27, array_filter($trend['points'], fn ($point) => $point['count'] === 0));
    }

    public function test_year_is_twelve_months_across_year_and_leap_day_boundaries(): void
    {
        $this->travelTo(CarbonImmutable::parse('2028-02-29 12:00:00', 'Asia/Jakarta'));
        $this->registration('BEFORE', '2027-02-28 23:59:59');
        $this->registration('FIRST', '2027-03-01 00:00:00');
        $this->registration('JANUARY', '2028-01-31 23:59:59');
        $this->registration('FEBRUARY', '2028-02-01 00:00:00');
        $this->registration('LEAP', '2028-02-29 23:59:59');
        $this->registration('AFTER', '2028-03-01 00:00:00');
        $trend = $this->trend('year');
        $this->assertCount(12, $trend['points']);
        $this->assertSame('2027-03', $trend['points'][0]['date']);
        $this->assertSame('2028-02', $trend['points'][11]['date']);
        $this->assertSame([1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 2], array_column($trend['points'], 'count'));
        $this->assertSame(4, $trend['total']);
    }

    public function test_jakarta_boundaries_do_not_shift_when_the_process_or_clock_uses_utc(): void
    {
        $original = date_default_timezone_get();
        try {
            date_default_timezone_set('UTC');
            $this->travelTo(CarbonImmutable::parse('2026-11-08 17:15:00', 'UTC'));
            $this->registration('OUTSIDE', '2026-11-02 23:59:59');
            $this->registration('FIRST', '2026-11-03 00:00:00');
            $this->registration('TODAY', '2026-11-09 00:00:00');
            $trend = $this->trend('week');
            $this->assertSame('2026-11-09', $trend['points'][6]['date']);
            $this->assertSame([1, 0, 0, 0, 0, 0, 1], array_column($trend['points'], 'count'));
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function test_later_check_in_or_queue_changes_do_not_recount_an_old_registration(): void
    {
        $this->registration('OLD', '2026-10-01 09:00:00', ['checked_in_at' => '2026-11-09 09:00:00', 'service_date' => '2026-11-09']);
        $this->registration('CANCELLED', '2026-11-09 09:00:00', ['queue_status' => 'cancelled']);
        $this->registration('NO-SHOW', '2026-11-09 09:00:00', ['queue_status' => 'no_show']);
        $this->registration('COMPLETED', '2026-11-09 09:00:00', ['queue_status' => 'completed']);
        $this->registration('NO-CREATION-TIME', null, ['reserved_at' => '2026-11-09 09:00:00']);
        $this->assertSame(3, $this->trend('week')['total']);
    }

    public static function periods(): array
    {
        return [['week', 7, '7 hari terakhir'], ['month', 30, '30 hari terakhir'], ['year', 12, '12 bulan terakhir']];
    }

    #[DataProvider('periods')]
    public function test_empty_periods_render_continuous_charts_without_daily_revenue_table(string $period, int $points, string $subtitle): void
    {
        $response = $this->get(route('admin.dashboard', ['registration_period' => $period]))->assertOk();
        $trend = $response->viewData('registrationTrend');
        $this->assertSame($period, $trend['period']);
        $this->assertCount($points, $trend['points']);
        $this->assertSame(array_fill(0, $points, 0), array_column($trend['points'], 'count'));
        $response->assertSee($subtitle)->assertSee('Belum ada pendaftaran pada periode ini.')
            ->assertSee('Tren Pendaftaran Pasien')->assertSee('Tren Pendapatan Apotek — 7 Hari Terakhir')
            ->assertDontSee('Rincian harian')->assertDontSee('@if')->assertDontSee('@endif');
        $html = $response->getContent();
        $this->assertDoesNotMatchRegularExpression('/NaN|Infinity/', $html);
        $this->assertSame($points, substr_count($html, 'data-registration-count="0"'));
        $this->assertMatchesRegularExpression('/<option value="'.$period.'" selected/', $html);
    }

    public function test_period_selection_changes_counts_without_changing_revenue_or_consultation_data(): void
    {
        $this->registration('WEEK', '2026-11-09 09:00:00');
        $this->registration('MONTH', '2026-10-20 09:00:00');
        $this->registration('YEAR', '2026-01-20 09:00:00');
        $previous = null;
        foreach (['week' => 1, 'month' => 2, 'year' => 3] as $period => $total) {
            $response = $this->get(route('admin.dashboard', ['registration_period' => $period]))->assertOk();
            $this->assertSame($total, $response->viewData('registrationTrend')['total']);
            $unchanged = [$response->viewData('dashboardRevenue'), $response->viewData('consultationsByDoctor')];
            if ($previous !== null) {
                $this->assertSame($previous, $unchanged);
            }
            $previous = $unchanged;
        }
        $this->get(route('admin.dashboard'))->assertOk()->assertViewHas('registrationTrend', fn ($trend) => $trend['period'] === 'week');
        $this->get(route('admin.dashboard', ['registration_period' => 'invalid']))->assertSessionHasErrors('registration_period');
        $this->get(route('admin.dashboard', ['registration_period' => ['year']]))->assertSessionHasErrors('registration_period');
    }

    private function trend(string $period): array
    {
        return app(AdminRegistrationTrendService::class)->summarize($period);
    }

    private function registration(string $id, ?string $createdAt, array $attributes = []): void
    {
        DB::table('visit_registrations')->insert(array_replace([
            'id_registrasi' => $id, 'id_pasien' => 'SAME-PATIENT', 'source' => 'reservation',
            'created_at' => $createdAt, 'updated_at' => '2026-11-09 12:00:00',
            'service_date' => '2026-11-09', 'queue_status' => 'waiting',
        ], $attributes));
    }
}
