<?php

namespace Tests\Feature;

use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KasirDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_and_non_cashier_are_blocked_while_cashier_can_access_dashboard(): void
    {
        $this->get(route('kasir.dashboard'))->assertRedirect(route('login'));
        $this->actingAs($this->user('admin'))->get(route('kasir.dashboard'))->assertForbidden();

        $this->actingAs($this->user('kasir'))->get(route('kasir.dashboard'))
            ->assertOk()
            ->assertSee('Pembayaran Berhasil Hari Ini')
            ->assertSee('Transaksi Berhasil')
            ->assertSee('Pendaftaran Hari Ini')
            ->assertSee('Menunggu Pembayaran')
            ->assertDontSee('Piutang')
            ->assertDontSee('Sales Performance')
            ->assertDontSee('Line chart placeholder');
    }

    public function test_successful_payment_kpis_use_latest_success_once_and_break_down_cash_and_qris(): void
    {
        $today = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->setTime(10, 0);
        CarbonImmutable::setTestNow($today);

        $cash = $this->transaction('TRX-DASH-CASH', 100000);
        $qris = $this->transaction('TRX-DASH-QRIS', 200000);
        $settled = $this->transaction('TRX-DASH-SETTLED', 300000);
        $old = $this->transaction('TRX-DASH-OLD', 900000);

        $this->payment($cash, 'cash', 'paid_by_customer', 100000, $today);
        $this->payment($qris, 'qris', 'paid_by_customer', 200000, $today->addMinutes(1));
        $this->payment($settled, 'qris', 'settled_to_bank', 300000, $today->addMinutes(2));
        $this->payment($old, 'qris', 'paid_by_customer', 111000, $today->addMinutes(3));
        $latest = $this->payment($old, 'qris', 'paid_by_customer', 222000, $today->addMinutes(4));
        $latest->created_at = $today->addMinutes(4);
        $latest->save();

        $response = $this->actingAs($this->user('kasir'))->get(route('kasir.dashboard'));

        $response->assertOk()
            ->assertSee('Rp 822.000')
            ->assertSee('>4<', false)
            ->assertSee('Rp 100.000')
            ->assertSee('Rp 722.000')
            ->assertSee('1 transaksi')
            ->assertSee('3 transaksi');

        CarbonImmutable::setTestNow();
    }

    public function test_unpaid_failed_and_expired_payments_are_not_successful_and_actionable_queue_is_bounded(): void
    {
        $patient = Pasien::create(['id_pasien' => 'PSN-DASH', 'no_rm' => 'RM-DASH', 'nama_pasien' => 'Pasien Dashboard', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'P']);
        $this->transaction('TRX-DASH-NONE', 10000, 'unpaid', $patient);
        $unpaidQris = $this->transaction('TRX-DASH-PENDING', 20000, 'unpaid', $patient);
        $this->payment($unpaidQris, 'qris', 'unpaid', 20000);
        $failed = $this->transaction('TRX-DASH-FAILED', 30000, 'unpaid', $patient);
        $this->payment($failed, 'qris', 'failed', 30000);
        $expired = $this->transaction('TRX-DASH-EXPIRED', 40000, 'unpaid', $patient);
        $this->payment($expired, 'qris', 'expired', 40000);
        $paid = $this->transaction('TRX-DASH-PAID', 50000, 'unpaid', $patient);
        $this->payment($paid, 'cash', 'paid_by_customer', 50000, CarbonImmutable::now(config('app.timezone')));

        for ($i = 1; $i <= 6; $i++) {
            $this->transaction('TRX-DASH-LIST-'.$i, 1000 + $i, 'unpaid', $patient);
        }

        $response = $this->actingAs($this->user('kasir'))->get(route('kasir.dashboard'));

        $response->assertOk()
            ->assertSee('Menunggu Pembayaran')
            ->assertViewHas('pendingCount', 10)
            ->assertSee('TRX-DASH-LIST-')
            ->assertDontSee('TRX-DASH-PAID')
            ->assertViewHas('pendingTransactions', fn ($rows) => $rows->count() === 5);
    }

    public function test_registration_kpi_does_not_count_rme_registered_at_without_a_visit_registration(): void
    {
        $now = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'))->setTime(9, 0);
        CarbonImmutable::setTestNow($now);
        $patient = Pasien::create(['id_pasien' => 'PSN-RME-DASH', 'no_rm' => 'RM-RME', 'nama_pasien' => 'Pasien RME', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'P']);

        $this->rme('RME-TODAY', $patient, $now);
        $this->rme('RME-YESTERDAY', $patient, $now->subDay());
        $this->rme('RME-NULL', $patient, null);

        $this->actingAs($this->user('kasir'))->get(route('kasir.dashboard'))
            ->assertOk()
            ->assertViewHas('registrationsToday', 0);

        CarbonImmutable::setTestNow();
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    private function transaction(string $id, int $total, string $status = 'unpaid', ?Pasien $patient = null): TransaksiPenjualan
    {
        return TransaksiPenjualan::create([
            'id_transaksi' => $id,
            'no_transaksi' => $id,
            'id_pasien' => $patient?->id_pasien,
            'tgl_transaksi' => CarbonImmutable::now()->toDateString(),
            'subtotal' => $total,
            'diskon' => 0,
            'total' => $total,
            'status_pembayaran' => $status,
        ]);
    }

    private function payment(TransaksiPenjualan $transaction, string $method, string $status, int $gross, ?CarbonImmutable $paidAt = null): Pembayaran
    {
        return Pembayaran::create([
            'id_pembayaran' => 'PAY-'.substr(hash('sha1', $transaction->id_transaksi.$method.$status.$gross.($paidAt?->toIso8601String() ?? '').uniqid()), 0, 22),
            'id_transaksi' => $transaction->id_transaksi,
            'tgl_pembayaran' => $paidAt,
            'metode_pembayaran' => $method,
            'status_pembayaran' => $status,
            'gross_amount' => $gross,
            'net_amount' => $gross,
        ]);
    }

    private function rme(string $id, Pasien $patient, ?CarbonImmutable $registeredAt): void
    {
        DB::table('rmes')->insert([
            'id_rme' => $id,
            'id_pasien' => $patient->id_pasien,
            'tgl_kunjungan' => ($registeredAt ?? CarbonImmutable::now())->toDateString(),
            'status_rme' => Rme::STATUS_DRAFT,
            'registered_at' => $registeredAt?->utc()->toDateTimeString(),
            'created_at' => CarbonImmutable::now()->utc(),
            'updated_at' => CarbonImmutable::now()->utc(),
        ]);
    }
}
