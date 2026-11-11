<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminDashboardAnalyticsService;
use App\Services\AdminRevenueAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminRevenueSchema;
use Tests\TestCase;

class AdminDashboardRevenueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AdminRevenueSchema::create();
        $this->travelTo(CarbonImmutable::parse('2026-10-30 12:00:00', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
    }

    public function test_total_trend_and_composition_share_report_revenue_not_customer_receipts(): void
    {
        $this->paid('MIXED', 135000, [['K', '411', 100000], ['K', '412', 18000], ['K', '212', 27000], ['D', '414', 10000]]);
        $before = $this->state();
        $data = $this->data();
        $this->assertSame(108000, $data['total']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 108000], array_column($data['trend'], 'amount'));
        $this->assertSame(['medicine' => 100000, 'services' => 18000], array_column($data['categories'], 'amount', 'key'));
        $this->assertSame(-10000, $data['adjustment']);
        $this->assertSame($data['total'], array_sum(array_column($data['categories'], 'amount')) + $data['adjustment']);
        $service = app(AdminDashboardAnalyticsService::class);
        $payments = $service->canonicalPayments(CarbonImmutable::parse('2026-10-24', 'Asia/Jakarta'), CarbonImmutable::parse('2026-10-31', 'Asia/Jakarta'));
        $report = app(AdminRevenueAnalyticsService::class)->summarizePayments($payments);
        $this->assertSame($report['net'], $data['total']);
        $this->assertSame(135000, $report['coverage']['receipts']);
        $this->assertSame(27000, $report['coverage']['doctor_liability']);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Rp 108.000')->assertSee('Potongan')
            ->assertSee('Sebelum potongan')->assertSee('Layanan Medis')
            ->assertDontSee('@if')->assertDontSee('@endif');
        $this->assertSame($before, $this->state());
    }

    public static function bookedCategories(): array
    {
        return [
            'medicine' => ['411', 'medicine'], 'consultation' => ['412', 'services'],
            'laboratory' => ['413', 'services'], 'treatment' => ['418', 'services'],
            'standalone compounding fee' => ['415', 'other'], 'standalone packaging' => ['416', 'other'],
            'standalone medical supplies' => ['417', 'other'], 'other recognized revenue' => ['450', 'other'],
        ];
    }

    #[DataProvider('bookedCategories')]
    public function test_every_booked_component_is_preserved_without_inventing_clinical_links(string $code, string $key): void
    {
        if ($code === '450') {
            DB::table('coas')->insert(['kode_akun' => '450', 'nama_akun' => 'Historical other revenue', 'tipe' => 'pendapatan']);
        }
        $this->paid('STANDALONE', 12345, [['K', $code, 12345]]);
        $before = $this->data();
        $this->assertSame(12345, $before['total']);
        $this->assertSame([$key => 12345], array_column($before['categories'], 'amount', 'key'));
        // Unrelated or ambiguous detail fan-out must never move or duplicate recognized revenue.
        foreach (range(1, 20) as $index) {
            DB::table('detail_transaksis')->insert(['id_transaksi' => 'T-STANDALONE', 'id_item' => 'JSA001',
                'nama_item_snapshot' => 'KONSULTASI DOKTER', 'kode_akun_pendapatan' => '412',
                'qty' => 1, 'harga_satuan' => 999, 'subtotal' => 999]);
        }
        $this->assertSame($before, $this->data());
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-revenue-category='));
        $this->assertStringContainsString('data-revenue-category="'.$key.'"', $html);
    }

    public function test_mixed_components_group_exactly_once_and_zero_groups_are_hidden(): void
    {
        $this->paid('ALL', 400, [['K', '411', 100], ['K', '412', 40], ['K', '413', 20], ['K', '418', 40],
            ['K', '415', 50], ['K', '416', 60], ['K', '417', 90]]);
        $data = $this->data();
        $this->assertSame(['medicine' => 100, 'services' => 100, 'other' => 200], array_column($data['categories'], 'amount', 'key'));
        $this->assertSame(400, $data['total']);
        $this->assertSame(400, array_sum(array_column($data['trend'], 'amount')));
        $this->assertCount(3, $data['categories']);
        $this->assertSame(0, $data['adjustment']);
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'data-revenue-category='));
        $this->assertStringNotContainsString('<dt>Potongan</dt>', $html);
        $this->assertStringNotContainsString('Sebelum potongan', $html);
        $this->assertStringNotContainsString('@if', $html);
        $this->assertStringNotContainsString('@endif', $html);
    }

    public function test_negative_revenue_remains_signed_and_discount_reversal_is_not_lost(): void
    {
        $this->paid('NEGATIVE', 100, [['D', '411', 20], ['K', '212', 120]]);
        $data = $this->data();
        $this->assertSame(-20, $data['total']);
        $this->assertSame(-20, $data['categories'][0]['amount']);
        $html = $this->get(route('admin.dashboard'))->assertOk()->assertSee('Rp -20')->getContent();
        $this->assertDoesNotMatchRegularExpression('/width:\s*-|NaN|Infinity/', $html);
        $this->paid('REVERSAL', 100, [['K', '411', 90], ['K', '414', 10]]);
        $data = $this->data();
        $this->assertSame(80, $data['total']);
        $this->assertSame(70, $data['categories'][0]['amount']);
        $this->assertSame(10, $data['adjustment']);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Penyesuaian')->assertSee('+ Rp 10');
    }

    public function test_categories_that_net_to_zero_are_hidden_after_grouping(): void
    {
        $this->paid('OFFSET', 100, [['K', '411', 100], ['K', '412', 40], ['D', '418', 40]]);
        $data = $this->data();
        $this->assertSame(100, $data['total']);
        $this->assertSame(['medicine' => 100], array_column($data['categories'], 'amount', 'key'));
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee('data-revenue-category="services"', false)
            ->assertDontSee('data-revenue-category="other"', false);
    }

    public function test_qris_mdr_and_later_payout_or_honor_settlement_do_not_change_dashboard_revenue(): void
    {
        $this->paid('QRIS', 10000, [['K', '411', 10000]], 'qris', 70);
        $before = $this->data();
        foreach (['qris_payout', 'doctor_fee_settlement'] as $type) {
            DB::table('jurnal_entries')->insert(['tgl_jurnal' => '2026-10-30', 'ref_type' => $type, 'ref_id' => 'QRIS',
                'kode_akun' => '411', 'posisi_dr_cr' => 'K', 'nominal' => 999999]);
        }
        $this->assertSame($before, $this->data());
        $this->assertSame(10000, $before['total']);
    }

    public function test_dashboard_has_one_revenue_chart_business_labels_and_no_technical_explanations(): void
    {
        $response = $this->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Tren Pendapatan Apotek — 7 Hari Terakhir')->assertSee('Komposisi Pendapatan')
            ->assertSee('Konsultasi per Dokter Bulan Ini')->assertSee('Pengguna')->assertSee('Dokter')->assertSee('Item')
            ->assertSee('Belum ada pendapatan dalam 7 hari terakhir.')
            ->assertDontSee('Tren Penjualan 7 Hari Terakhir')->assertDontSee('Tren Pendapatan Berdasarkan Akun')
            ->assertDontSee('Komposisi Pendapatan Berdasarkan Akun');
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//svg[@data-revenue-trend-chart]')->length);
        $this->assertSame(1, $xpath->query('//svg[@data-revenue-trend-chart]/polyline')->length);
        $this->assertSame(0, $xpath->query('//table[@data-revenue-trend-values]')->length);
        $this->assertSame(7, $xpath->query('//svg[@data-revenue-trend-chart]/*[local-name()="circle"]/*[local-name()="title"]')->length);
        $response->assertDontSee('Rincian harian')->assertDontSee('@if')->assertDontSee('@endif');
        $this->assertSame(0, $xpath->query('//*[@data-revenue-category]')->length);
        $text = mb_strtolower($xpath->query('//*[@data-admin-revenue-analytics]')->item(0)->textContent);
        foreach (['jurnal', 'rekonsiliasi', 'mdr', 'akun 414', 'per akun', 'hak dokter'] as $technical) {
            $this->assertStringNotContainsString($technical, $text);
        }
    }

    private function paid(string $id, int $gross, array $lines, string $method = 'cash', int $mdr = 0): void
    {
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => 'T-'.$id, 'no_transaksi' => 'TRX-'.$id, 'tgl_transaksi' => '2026-10-01']);
        DB::table('pembayarans')->insert(['id_pembayaran' => $id, 'id_transaksi' => 'T-'.$id,
            'metode_pembayaran' => $method, 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => $gross,
            'net_amount' => $gross - $mdr, 'fee_mdr' => $mdr, 'tgl_pembayaran' => '2026-10-30 12:00:00']);
        $lines[] = ['D', $method === 'qris' ? '113' : '111', $gross - $mdr];
        if ($mdr > 0) {
            $lines[] = ['D', '521', $mdr];
        }
        foreach ($lines as [$side, $account, $amount]) {
            DB::table('jurnal_entries')->insert(['tgl_jurnal' => '2026-09-01', 'ref_type' => 'payment', 'ref_id' => $id,
                'kode_akun' => $account, 'posisi_dr_cr' => $side, 'nominal' => $amount]);
        }
    }

    private function data(): array
    {
        return app(AdminDashboardAnalyticsService::class)->dashboardData()['dashboardRevenue'];
    }

    private function state(): string
    {
        return json_encode([DB::table('jurnal_entries')->get(), DB::table('pembayarans')->get(), DB::table('transaksi_penjualans')->get()]);
    }
}
