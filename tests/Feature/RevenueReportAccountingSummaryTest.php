<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\LaporanPenjualanController;
use App\Models\User;
use App\Services\SalesReportPdfLayout;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\JournalReportSchema;
use Tests\TestCase;

class RevenueReportAccountingSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        JournalReportSchema::create();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
    }

    private function transaction(string $id, int $bill = 100): void
    {
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => $id, 'no_transaksi' => 'TRX-'.$id, 'tgl_transaksi' => '2026-10-01']);
        DB::table('detail_transaksis')->insert(['id_transaksi' => $id, 'nama_item_snapshot' => 'Obat historis',
            'kode_akun_pendapatan' => '411', 'qty' => 1, 'harga_satuan' => $bill, 'subtotal' => $bill]);
    }

    private function payment(string $id, string $trx, string $date = '2026-11-04 10:00:00', int $gross = 100,
        string $method = 'cash', string $status = 'paid_by_customer', ?string $created = null): void
    {
        DB::table('pembayarans')->insert(['id_pembayaran' => $id, 'id_transaksi' => $trx, 'tgl_pembayaran' => $date,
            'gross_amount' => $gross, 'metode_pembayaran' => $method, 'status_pembayaran' => $status,
            'net_amount' => $gross, 'created_at' => $created]);
    }

    private function lines(string $id, array $lines, string $type = 'payment', string $date = '2026-12-01'): void
    {
        foreach ($lines as [$code, $side, $amount]) {
            DB::table('jurnal_entries')->insert(['ref_type' => $type, 'ref_id' => $id, 'tgl_jurnal' => $date,
                'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'keterangan' => 'Fakta tersimpan']);
        }
    }

    private function data(array $filters = []): array
    {
        return $this->get(route('admin.laporan.penjualan', $filters))->assertOk()->original->getData();
    }

    public function test_canonical_ids_ties_null_creation_and_global_cross_period_method_selection(): void
    {
        $this->transaction('A');
        $this->payment('A1', 'A');
        $this->payment('A2', 'A');
        $this->lines('A2', [['111', 'D', 100], ['411', 'K', 100]]);
        $this->transaction('B');
        $this->payment('B9', 'B', created: null);
        $this->payment('B1', 'B', created: '2026-11-04 09:00:00');
        $this->lines('B1', [['111', 'D', 100], ['411', 'K', 100]]);
        $this->transaction('C');
        $this->payment('C1', 'C', '2026-10-31 23:59:59');
        $this->payment('C2', 'C', '2026-11-01 00:00:00', method: 'qris');
        $this->lines('C2', [['113', 'D', 100], ['411', 'K', 100]]);
        $this->payment('A3', 'A', '2026-11-05 12:00:00', status: 'failed');
        $data = $this->data();
        $this->assertSame(['B1', 'A2', 'C2'], $data['transactions']->pluck('report_payment_id')->all());
        $this->assertSame(3, $data['accounting']['coverage']['payment_count']);
        $this->assertSame(300, $data['accounting']['coverage']['receipts']);
        $this->assertSame(300, $data['accounting']['net']);
        $this->assertSame('C2', $data['transactions']->last()->payoutPaymentId);
        $this->assertTrue($data['transactions']->last()->qrisPayoutEligible);
        $this->assertCount(0, $this->data(['from' => '2026-10-31', 'to' => '2026-10-31'])['transactions']);
        $cash = $this->data(['method' => 'cash']);
        $this->assertSame(['B1', 'A2'], $cash['transactions']->pluck('report_payment_id')->all());
        $this->assertSame(2, $cash['accounting']['coverage']['payment_count']);
        $search = $this->data(['q' => 'TRX-C']);
        $this->assertSame(['C2'], $search['transactions']->pluck('report_payment_id')->all());
        $this->assertSame(1, $search['accounting']['coverage']['covered_count']);
        $this->assertSame(0, $this->data(['q' => '0'])['accounting']['coverage']['payment_count']);
    }

    public function test_actual_receipts_doctor_split_mdr_payout_and_honor_exclusion_and_pdf_parity(): void
    {
        $this->transaction('A', 250000);
        DB::table('transaksi_penjualans')->where('id_transaksi', 'A')->update(['diskon' => 20]);
        $this->payment('P', 'A', gross: 200000, method: 'qris');
        $this->lines('P', [['113', 'D', 198600], ['521', 'D', 1400], ['412', 'K', 80000], ['212', 'K', 120000]]);
        $this->lines('P', [['112', 'D', 198600], ['113', 'K', 198600]], 'qris_payout');
        $this->lines('HF-OTHER', [['212', 'D', 120000], ['112', 'K', 120000]], 'doctor_fee_settlement');
        $before = $this->snapshot();
        $filters = ['from' => '2026-11-01', 'to' => '2026-11-05', 'method' => 'qris'];
        $data = $this->data($filters);
        $a = $data['accounting'];
        $this->assertSame(80000, $a['net']);
        $this->assertSame(200000, $a['coverage']['receipts']);
        $this->assertSame(120000, $a['coverage']['doctor_liability']);
        $this->assertSame(0, $a['coverage']['difference']);
        $this->assertSame(200000, $data['billTotal']);
        $this->assertSame(50000, $data['dailyTotals']['diskon']);
        $this->assertStringContainsString('bagian bulan', $data['monthLabel']);
        $this->assertTrue($data['transactions']->first()->qrisPayoutSettled);
        $pdfData = $this->exportPayload($filters);
        $this->assertSame($data['accounting'], $pdfData['accounting']);
        $this->assertSame($data['dailyTotals'], $pdfData['dailyTotals']);
        $this->assertSame($data['transactions']->pluck('report_payment_id')->all(), $pdfData['transactions']->pluck('report_payment_id')->all());
        $html = view('shared.reports.revenue-accounting-summary', $data)->render();
        $pdfHtml = view('admin.laporan.penjualan-pdf', $pdfData)->render();
        $this->assertSame($this->summaryText($html), $this->summaryText($pdfHtml));
        foreach (['Rp 80.000', 'Rp 200.000', 'Rp 120.000', 'Ringkasan Pendapatan', 'Tanggal'] as $text) {
            $this->assertStringContainsString($text, $pdfHtml);
        }
        $this->assertStringNotContainsString('Konfirmasi Dana Masuk', $pdfHtml);
        $this->assertStringStartsWith('%PDF-', app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', $pdfData)->output());
        $this->get(route('admin.laporan.penjualan.cetak', $filters))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_payment_amount_is_not_replaced_by_operational_bill_total(): void
    {
        $this->transaction('A', 500);
        $this->payment('P', 'A', gross: 100);
        $this->lines('P', [['111', 'D', 100], ['411', 'K', 100]]);
        $data = $this->data();
        $this->assertSame(100, $data['accounting']['coverage']['receipts']);
        $this->assertSame(500, $data['billTotal']);
        $this->assertSame(500, $data['dailyTotals']['total']);
        $this->get(route('admin.laporan.penjualan'))->assertSee('Rp -400');
    }

    public function test_signed_revenue_and_contra_reversals_use_persisted_movements_once(): void
    {
        $this->transaction('A');
        $this->payment('P', 'A');
        $this->lines('P', [['111', 'D', 100], ['411', 'K', 100], ['414', 'D', 10], ['411', 'K', 10], ['414', 'K', 5], ['411', 'D', 5]]);
        $data = $this->data();
        $this->assertSame(105, $data['accounting']['recorded']);
        $this->assertSame(5, $data['accounting']['discount']);
        $this->assertSame(100, $data['accounting']['net']);
        $this->assertSame(0, $data['accounting']['coverage']['flagged_count']);
    }

    public static function invalidGroups(): array
    {
        return [
            'missing' => [[], 'missing'],
            'unbalanced' => [[['111', 'D', 100], ['411', 'K', 90]], 'unbalanced'],
            'unmapped' => [[['111', 'D', 100], ['999', 'K', 100]], 'unmapped_account'],
            'incomplete' => [[['111', 'D', 50], ['411', 'K', 50]], 'incomplete'],
            'reconciliation' => [[['111', 'D', 100], ['411', 'K', 80], ['212', 'K', 10], ['219', 'K', 10]], 'reconciliation'],
            'invalid entry' => [[['111', 'D', 100], ['411', 'K', 100], ['414', 'D', 0]], 'invalid_entry'],
        ];
    }

    #[DataProvider('invalidGroups')]
    public function test_uncovered_groups_are_explicit_and_not_fabricated(array $lines, string $status): void
    {
        DB::table('coas')->insert(['kode_akun' => '219', 'nama_akun' => 'Kewajiban lain', 'tipe' => 'kewajiban']);
        $this->transaction('A');
        $this->payment('P', 'A');
        $this->lines('P', $lines);
        $data = $this->data();
        $this->assertSame(0, $data['accounting']['coverage']['covered_count']);
        $this->assertSame(100, $data['accounting']['coverage']['excluded_receipts']);
        $this->assertSame($status, $data['accounting']['coverage']['diagnostics'][0]['status']);
        $html = view('shared.reports.revenue-accounting-summary', $data)->render();
        $this->assertStringContainsString('Belum dapat ditentukan', $html);
        $this->assertStringContainsString('Cakupan belum lengkap', $html);
        $this->assertSame($this->summaryText($html), $this->summaryText(view('admin.laporan.penjualan-pdf', $this->exportPayload([]))->render()));
    }

    public function test_partial_coverage_and_manual_or_old_journals_are_not_merged(): void
    {
        foreach (['A', 'B'] as $id) {
            $this->transaction($id);
            $this->payment('P'.$id, $id);
        }
        $this->lines('PA', [['111', 'D', 100], ['411', 'K', 100]]);
        $this->lines('A', [['111', 'D', 900], ['411', 'K', 900]], 'revenue');
        $this->lines('MANUAL', [['111', 'D', 999], ['411', 'K', 999]], 'adjustment');
        $data = $this->data();
        $this->assertSame(100, $data['accounting']['net']);
        $this->assertSame(1, $data['accounting']['coverage']['covered_count']);
        $this->assertSame(200, $data['accounting']['coverage']['receipts']);
        $this->assertSame(1, $data['accounting']['coverage']['legacy_count']);
        $this->get(route('admin.laporan.penjualan'))->assertSee('Pendapatan Apotek')->assertSee('Jurnal di luar referensi pembayaran tidak digabungkan');
    }

    public function test_empty_scope_and_inclusive_start_exclusive_next_day(): void
    {
        $this->transaction('A');
        $this->payment('PA', 'A', '2026-11-04 23:59:59');
        $this->lines('PA', [['111', 'D', 100], ['411', 'K', 100]]);
        $this->transaction('B');
        $this->payment('PB', 'B', '2026-11-05 00:00:00');
        $data = $this->data(['from' => '2026-11-04', 'to' => '2026-11-04']);
        $this->assertSame(['PA'], $data['transactions']->pluck('report_payment_id')->all());
        $empty = $this->data(['from' => '2026-11-06', 'to' => '2026-11-06']);
        $this->assertSame(0, $empty['accounting']['net']);
        $this->assertSame(0, $empty['accounting']['coverage']['payment_count']);
        $this->assertSame(0, $empty['dailyTotals']['total']);
        $this->assertStringContainsString('Tidak ada pembayaran pelanggan', view('shared.reports.revenue-accounting-summary', $empty)->render());
    }

    public function test_invalid_filters_fail_validation(): void
    {
        foreach ([['from' => 'bad'], ['from' => '2026-11-05', 'to' => '2026-11-04'], ['method' => 'bank'], ['q' => str_repeat('a', 101)]] as $filters) {
            $this->get(route('admin.laporan.penjualan', $filters))->assertSessionHasErrors();
            $this->get(route('admin.laporan.penjualan.cetak', $filters))->assertSessionHasErrors();
        }
        $this->data(['to' => '2026-11-05']);
    }

    public function test_accounting_queries_and_html_summary_loading_are_bounded(): void
    {
        $counts = [];
        foreach ([1, 50] as $size) {
            foreach (range(1, $size) as $i) {
                if (DB::table('transaksi_penjualans')->where('id_transaksi', 'T'.$i)->exists()) {
                    continue;
                }
                $this->transaction('T'.$i);
                $this->payment('P'.$i, 'T'.$i);
                $this->lines('P'.$i, [['111', 'D', 100], ['411', 'K', 100]]);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->data();
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }
        $this->assertSame($counts[0], $counts[1]);
        $this->assertLessThanOrEqual(16, $counts[1]);
        foreach (range(51, 270) as $i) {
            $this->transaction('T'.$i);
            $this->payment('P'.$i, 'T'.$i);
        }
        $data = $this->data();
        $this->assertCount(25, $data['transactions']);
        $this->assertSame(270, $data['accounting']['coverage']['payment_count']);
        $this->assertSame(27000, $data['billTotal']);
    }

    private function exportPayload(array $filters): array
    {
        $filters += ['from' => null, 'to' => null, 'method' => null, 'q' => null];
        $controller = app(LaporanPenjualanController::class);
        $call = fn ($method, ...$args) => (new ReflectionMethod($controller, $method))->invoke($controller, ...$args);
        $rows = $call('buildReportQuery', $filters)->get();
        $call('applyReportFields', $rows);
        $call('applyPdfFields', $rows);
        [$dailyLabel, $dailyTotals] = $call('buildDailySummary', $filters, $rows);
        [$monthLabel, $monthTotals] = $call('buildMonthSummary', $filters, $rows);

        return ['transactions' => $rows, 'filters' => $filters, 'periodLabel' => $call('buildPeriodLabel', $filters),
            'accounting' => $call('buildAccountingSummary', $filters), 'billTotal' => $rows->sum('jumlah_neto')]
            + compact('dailyLabel', 'dailyTotals', 'monthLabel', 'monthTotals');
    }

    private function summaryText(string $html): string
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $summary = (new \DOMXPath($dom))->query('//section[@data-revenue-summary]')->item(0);
        $this->assertNotNull($summary);

        return preg_replace('/\s+/u', ' ', trim($summary->textContent));
    }

    private function snapshot(): string
    {
        return collect(['transaksi_penjualans', 'pembayarans', 'detail_transaksis', 'jurnal_entries', 'coas'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()])->toJson();
    }
}
