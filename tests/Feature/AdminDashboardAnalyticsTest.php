<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\Support\AdminRevenueSchema;
use Tests\TestCase;

class AdminDashboardAnalyticsTest extends TestCase
{
    private User $admin;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        AdminRevenueSchema::create();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 00:15:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
    }

    public function test_revenue_chart_uses_latest_successful_postings_for_seven_jakarta_days(): void
    {
        $this->payment('cash', 'paid_by_customer', 2000, '2026-10-19 00:00:00', 10000, 80);
        $this->payment('qris', 'paid_by_customer', 3000, '2026-10-20 12:00:00');
        $this->payment('qris', 'settled_to_bank', 4000, '2026-10-22 09:00:00');

        $duplicate = $this->transaction(1000);
        $this->insertPayment($duplicate, 'qris', 'paid_by_customer', 1000, '2026-10-20 13:00:00', 'DUP-OLD');
        $this->insertPayment($duplicate, 'qris', 'paid_by_customer', 1700, '2026-10-22 10:00:00', 'DUP-NEW');

        $outsideLatest = $this->transaction(9000);
        $this->insertPayment($outsideLatest, 'cash', 'paid_by_customer', 9000, '2026-10-19 08:00:00', 'RANGE-OLD');
        $this->insertPayment($outsideLatest, 'cash', 'paid_by_customer', 9500, '2026-10-26 08:00:00', 'RANGE-NEW');

        $this->payment('qris', 'failed', 5000, '2026-10-21 10:00:00');
        $this->payment('qris', 'unpaid', 6000, '2026-10-23 10:00:00');
        $this->payment('cash', 'paid_by_customer', 7000, '2026-10-18 23:59:59');
        $this->payment('cash', 'paid_by_customer', 8000, '2026-10-26 00:00:00');

        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Rp 2.000')->assertSee('Rp 5.700');
        $trend = $response->viewData('dashboardRevenue')['trend'];
        $this->assertSame(1, $response->viewData('userCount'));
        $this->assertSame(0, $response->viewData('dokterCount'));
        $this->assertSame(0, $response->viewData('itemCount'));
        $this->assertSame(10700, $response->viewData('revenueAnalytics')['coverage']['receipts']);

        $this->assertSame(array_map(fn ($day) => '2026-10-'.$day, range(19, 25)), array_column($trend, 'date'));
        $this->assertSame([2000, 3000, 0, 5700, 0, 0, 0], array_column($trend, 'amount'));
        $this->assertSame(7, count($trend));
    }

    public function test_consultation_chart_counts_final_current_month_rmes_including_legacy_and_inactive_doctors(): void
    {
        $activeDoctor = $this->doctor('ACTIVE', 'dr. Aktif', 'active');
        $inactiveDoctor = $this->doctor('INACTIVE', 'dr. Nonaktif', 'inactive');
        $zeroDoctor = $this->doctor('ZERO', 'dr. Tanpa Konsultasi', 'active');
        $patient = Pasien::create([
            'id_pasien' => 'PSN-ADMIN-DASH', 'no_rm' => 'RM-ADMIN-DASH', 'nama_pasien' => 'Pasien Dashboard',
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'P',
        ]);

        $this->rme($activeDoctor, $patient, '2026-10-01', 'final');
        $this->rme($activeDoctor, $patient, '2026-10-25', 'final');
        $this->rme($activeDoctor, $patient, '2026-10-25', 'draft');
        $this->rme($activeDoctor, $patient, '2026-10-25', 'claimed');
        $this->rme($activeDoctor, $patient, '2026-09-30', 'final');
        $this->rme($activeDoctor, $patient, '2026-11-01', 'final');
        $this->rme($inactiveDoctor, $patient, '2026-10-20', 'final'); // Legacy RME without registration.

        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();
        $rows = $response->viewData('consultationsByDoctor');
        $this->assertSame(4, $response->viewData('userCount'));
        $this->assertSame(3, $response->viewData('dokterCount'));
        $this->assertSame(0, $response->viewData('itemCount'));

        $this->assertSame([
            ['doctor_id' => $activeDoctor->id_dokter, 'doctor_name' => 'dr. Aktif', 'count' => 2],
            ['doctor_id' => $inactiveDoctor->id_dokter, 'doctor_name' => 'dr. Nonaktif', 'count' => 1],
        ], $rows);
        $this->assertDatabaseCount('visit_registrations', 0);
        $response->assertSee('dr. Nonaktif')->assertDontSee('dr. Tanpa Konsultasi');
    }

    public function test_dashboard_renders_both_charts_without_settings_card_and_has_consultation_empty_state(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();

        $response->assertSee('Tren Pendapatan Apotek — 7 Hari Terakhir')
            ->assertSee('Konsultasi per Dokter Bulan Ini')
            ->assertSee('data-revenue-trend-chart', false)
            ->assertSee('data-admin-dashboard-analytics', false)
            ->assertSee('Belum ada konsultasi selesai bulan ini.')
            ->assertDontSee('System Settings')
            ->assertDontSee('Buka Settings');
    }

    private function doctor(string $id, string $name, string $status): Dokter
    {
        $user = User::factory()->create(['name' => $name, 'role' => 'dokter', 'status' => $status]);

        return Dokter::create(['id_dokter' => 'DKT-DASH-'.$id, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function rme(Dokter $doctor, Pasien $patient, string $date, string $status): Rme
    {
        return Rme::create([
            'id_rme' => 'RME-ADMIN-DASH-'.++$this->sequence,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => $date,
            'status_rme' => $status,
        ]);
    }

    private function transaction(int $total, int $discount = 0): TransaksiPenjualan
    {
        $id = 'TRX-ADMIN-DASH-'.++$this->sequence;

        return TransaksiPenjualan::create([
            'id_transaksi' => $id,
            'no_transaksi' => $id,
            'tgl_transaksi' => '2026-10-01',
            'subtotal' => $total,
            'diskon' => $discount,
            'total' => max($total - (int) round($total * $discount / 100), 0),
            'status_pembayaran' => 'paid',
        ]);
    }

    private function payment(string $method, string $status, int $amount, string $paidAt, int $subtotal = 0, int $discount = 0): void
    {
        $trx = $this->transaction($subtotal ?: $amount, $discount);
        $this->insertPayment($trx, $method, $status, $amount, $paidAt, 'PAY-'.$this->sequence);
    }

    private function insertPayment(TransaksiPenjualan $trx, string $method, string $status, int $amount, string $paidAt, string $suffix): void
    {
        $id = 'PAY-ADMIN-DASH-'.$suffix;

        \App\Models\Pembayaran::create([
            'id_pembayaran' => $id,
            'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => $method,
            'status_pembayaran' => $status,
            'gross_amount' => $amount,
            'net_amount' => $amount,
            'tgl_pembayaran' => $paidAt,
        ]);
        foreach ([['D', $method === 'qris' ? '113' : '111'], ['K', '411']] as [$side, $account]) {
            \Illuminate\Support\Facades\DB::table('jurnal_entries')->insert([
                'tgl_jurnal' => '2026-10-01', 'ref_type' => 'payment', 'ref_id' => $id,
                'kode_akun' => $account, 'posisi_dr_cr' => $side, 'nominal' => $amount,
            ]);
        }
    }
}
