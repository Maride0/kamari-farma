<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\Pembayaran;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\AdminDashboardAnalyticsService;
use App\Services\AdminRevenueAnalyticsService;
use App\Services\PaymentJournalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdminRevenueSchema;
use Tests\TestCase;

class AdminRevenueAnalyticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AdminRevenueSchema::create();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-30 12:00:00', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
    }

    public static function accounts(): array
    {
        return array_map(fn ($code) => [(string) $code], array_keys(AdminRevenueAnalyticsService::ACCOUNTS));
    }

    #[DataProvider('accounts')]
    public function test_known_account_uses_only_its_booked_amount_and_zero_fills_other_days(string $code): void
    {
        $this->paid('P', 12345, [['K', $code, 12345]]);
        $data = $this->data();
        $category = collect($data['categories'])->firstWhere('code', $code);
        $this->assertSame(AdminRevenueAnalyticsService::ACCOUNTS[$code], $category['name']);
        $this->assertSame(12345, $category['amount']);
        $this->assertSame(12345, $data['recorded']);
        $this->assertSame(12345, $data['net']);
        $this->assertSame(0, $data['coverage']['difference']);
        $this->assertSame(1, $data['coverage']['covered_count']);
        $series = collect($data['series'])->firstWhere('code', $code);
        $this->assertSame([0, 0, 0, 0, 0, 0, 12345], $series['values']);
        $this->assertSame(['2026-10-24', '2026-10-25', '2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29', '2026-10-30'], $data['dates']);
    }

    public static function successfulMethods(): array
    {
        return [['cash', 'paid_by_customer'], ['qris', 'paid_by_customer'], ['qris', 'settled_to_bank']];
    }

    #[DataProvider('successfulMethods')]
    public function test_ordinary_successful_cash_and_qris_eligibility(string $method, string $status): void
    {
        $this->paid('P', 100, [['K', '411', 100]], method: $method, status: $status);
        $this->assertSame(100, $this->data()['net']);
    }

    public static function excludedStatuses(): array
    {
        return [['unpaid'], ['pending'], ['failed'], ['expired'], ['cancelled']];
    }

    #[DataProvider('excludedStatuses')]
    public function test_unsuccessful_payments_do_not_contribute_even_with_journal_rows(string $status): void
    {
        $this->paid('P', 100, [['K', '411', 100]], status: $status);
        $this->assertSame(0, $this->data()['coverage']['payment_count']);
        $this->assertSame(0, $this->data()['net']);
    }

    public function test_undated_payment_is_excluded_and_cash_settled_to_bank_keeps_existing_semantics(): void
    {
        $this->paid('P', 100, [['K', '411', 100]], date: null);
        $this->paid('C', 100, [['K', '411', 100]], method: 'cash', status: 'settled_to_bank');
        $this->assertSame(0, $this->data()['coverage']['payment_count']);
    }

    public function test_jakarta_calendar_boundaries_use_payment_time_not_journal_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-29 17:15:00', 'UTC'));
        foreach (['2026-10-23 23:59:59', '2026-10-24 00:00:00', '2026-10-30 23:59:59', '2026-10-31 00:00:00'] as $index => $date) {
            $this->paid('P'.$index, 100, [['K', '411', 100]], date: $date);
        }
        $data = $this->data();
        $this->assertSame(2, $data['coverage']['payment_count']);
        $this->assertSame(200, $data['net']);
        $this->assertSame([100, 0, 0, 0, 0, 0, 100], $data['series'][0]['values']);
        $dashboard = app(AdminDashboardAnalyticsService::class)->dashboardData()['dashboardRevenue'];
        $this->assertSame([100, 0, 0, 0, 0, 0, 100], array_column($dashboard['trend'], 'amount'));
        $this->assertSame(200, $dashboard['total']);
    }

    public function test_canonical_payment_ties_are_null_safe_and_use_creation_then_primary_key(): void
    {
        $this->paid('A1', 100, [['K', '411', 100]], transaction: 'A', created: null);
        $this->paid('A2', 200, [['K', '411', 200]], transaction: 'A', created: null);
        $this->paid('B9', 300, [['K', '411', 300]], transaction: 'B', created: null);
        $this->paid('B1', 400, [['K', '411', 400]], transaction: 'B', created: '2026-10-30 10:00:00');
        $this->paid('C1', 500, [['K', '411', 500]], transaction: 'C');
        $this->paid('C2', 600, [['K', '411', 600]], transaction: 'C');
        $query = app(AdminDashboardAnalyticsService::class)->canonicalPayments($this->start(), $this->start()->addDays(7));
        $this->assertSame(['A2', 'B1', 'C2'], $query->orderBy('p.id_pembayaran')->pluck('p.id_pembayaran')->all());
        $all = app(AdminDashboardAnalyticsService::class)->dashboardData();
        $this->assertSame(1200, array_sum(array_column($all['dashboardRevenue']['trend'], 'amount')));
        $this->assertSame(1200, $all['revenueAnalytics']['net']);
        $this->assertSame(3, $all['revenueAnalytics']['coverage']['payment_count']);
    }

    public function test_latest_success_is_global_and_later_pending_does_not_hide_an_older_success(): void
    {
        $this->paid('A1', 100, [['K', '411', 100]], date: '2026-10-24 12:00:00', transaction: 'A');
        $this->paid('A2', 200, [['K', '411', 200]], date: '2026-10-31 12:00:00', transaction: 'A');
        $this->paid('B1', 300, [['K', '411', 300]], transaction: 'B');
        $this->payment('B2', 999, date: '2026-10-30 13:00:00', transaction: 'B', status: 'pending');
        $all = app(AdminDashboardAnalyticsService::class)->dashboardData();
        $this->assertSame(300, array_sum(array_column($all['dashboardRevenue']['trend'], 'amount')));
        $this->assertSame(300, $all['revenueAnalytics']['net']);
    }

    public function test_actual_payment_journal_discount_split_reconciles_and_ignores_later_honor_setting(): void
    {
        $this->payment('P', 135000);
        DB::table('settings')->insert(['key' => 'doctor_fee_percent', 'value' => '60']);
        $trx = new TransaksiPenjualan(['id_transaksi' => 'TRX-P', 'no_transaksi' => 'TRX-P', 'diskon' => 10]);
        $medicine = new DetailTransaksi(['id_item' => 'MED', 'subtotal' => 100000, 'kode_akun_pendapatan' => '411']);
        $medicine->setRelation('item', new Item(['tipe_item' => 'obat']));
        $consultation = new DetailTransaksi(['id_item' => 'JSA001', 'subtotal' => 50000, 'kode_akun_pendapatan' => '412']);
        $consultation->setRelation('item', new Item(['tipe_item' => 'jasa']));
        $trx->setRelation('detailTransaksis', new Collection([$medicine, $consultation]));
        $method = new \ReflectionMethod(PaymentJournalService::class, 'paymentEntries');
        $entries = $method->invoke(app(PaymentJournalService::class), Pembayaran::findOrFail('P'), $trx, [['account' => '111', 'amount' => 135000, 'label' => 'Kas']]);
        DB::table('jurnal_entries')->insert($entries);
        $before = $this->data();
        $this->assertSame(118000, $before['recorded']);
        $this->assertSame(10000, $before['discount']);
        $this->assertSame(108000, $before['net']);
        $this->assertSame(27000, $before['coverage']['doctor_liability']);
        $this->assertSame(135000, $before['coverage']['covered_receipts']);
        $this->assertSame(0, $before['coverage']['difference']);
        $this->assertSame(-10000, collect($before['series'])->firstWhere('code', 'discount')['values'][6]);
        Setting::set('doctor_fee_percent', 90);
        $this->assertSame($before, $this->data());
    }

    public function test_qris_mdr_payout_doctor_settlement_and_legacy_journals_cannot_inflate_revenue(): void
    {
        $this->payment('P', 135000, method: 'qris', status: 'settled_to_bank');
        $this->journal('P', [['K', '411', 100000], ['K', '412', 18000], ['K', '212', 27000], ['D', '414', 10000], ['D', '113', 134055], ['D', '521', 945]]);
        foreach (['qris_payout', 'doctor_fee_settlement', 'doctor_fee'] as $type) {
            $this->journal('P', [['K', '411', 999999], ['D', '111', 999999]], $type);
        }
        $this->journal('TRX-P', [['K', '411', 999999], ['D', '111', 999999]], 'revenue');
        $data = $this->data();
        $this->assertSame(108000, $data['net']);
        $this->assertSame(27000, $data['coverage']['doctor_liability']);
        $this->assertSame(0, $data['coverage']['flagged_count']);
        $this->assertSame(1, $data['coverage']['legacy_count']);
        $this->assertSame(0, $data['coverage']['difference']);
    }

    public function test_racikan_components_are_only_booked_once_regardless_of_detail_fanout(): void
    {
        $this->paid('P', 130, [['K', '411', 100], ['K', '415', 20], ['K', '416', 10]]);
        $before = $this->data();
        foreach (range(1, 50) as $i) {
            DB::table('detail_transaksis')->insert(['id_transaksi' => 'TRX-P', 'id_item' => 'ingredient-'.$i, 'qty' => 1, 'harga_satuan' => 100, 'subtotal' => 100, 'kode_akun_pendapatan' => '411', 'source' => 'eresep']);
        }
        $this->assertSame($before, $this->data());
        $this->assertSame([100, 0, 0, 20, 10, 0, 0, 0], array_column($before['categories'], 'amount'));
    }

    public function test_other_revenue_is_explicit_ordered_and_uses_actual_coa_names_even_when_inactive(): void
    {
        DB::table('coas')->insert([
            ['kode_akun' => '450', 'nama_akun' => 'Pendapatan Khusus', 'tipe' => 'revenue', 'status' => 'nonaktif'],
            ['kode_akun' => '419', 'nama_akun' => 'Pendapatan Imunisasi', 'tipe' => 'pendapatan', 'status' => 'aktif'],
        ]);
        $this->paid('P', 300, [['K', '450', 200], ['K', '419', 100]]);
        $data = $this->data();
        $this->assertSame(300, collect($data['categories'])->firstWhere('code', 'other')['amount']);
        $this->assertSame(['419', '450'], array_column($data['other_accounts'], 'code'));
        $this->assertSame('Pendapatan Khusus', $data['other_accounts'][1]['name']);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Lainnya')->assertDontSee('Pendapatan Khusus');
    }

    public function test_inactive_or_remapped_item_master_never_reclassifies_posted_revenue(): void
    {
        DB::table('items')->insert(['id_item' => 'MED', 'nama_item' => 'Old', 'tipe_item' => 'obat', 'kode_akun_pendapatan' => '411']);
        $this->paid('P', 100, [['K', '411', 100]]);
        $before = $this->data();
        DB::table('items')->where('id_item', 'MED')->update(['is_active' => false, 'nama_item' => 'Changed', 'tipe_item' => 'jasa', 'kode_akun_pendapatan' => '418']);
        DB::table('coas')->where('kode_akun', '411')->update(['status' => 'nonaktif']);
        $this->assertSame($before, $this->data());
    }

    public static function coverageProblems(): array
    {
        return [['missing'], ['unbalanced'], ['incomplete'], ['reconciliation'], ['unmapped_account'], ['invalid_entry']];
    }

    #[DataProvider('coverageProblems')]
    public function test_suspect_journals_are_excluded_and_explained_without_mutating_any_rows(string $problem): void
    {
        $this->payment('P', 100);
        DB::table('coas')->insert(['kode_akun' => '213', 'nama_akun' => 'Other liability', 'tipe' => 'kewajiban']);
        $lines = match ($problem) {
            'missing' => [],
            'unbalanced' => [['D', '111', 100], ['K', '411', 99]],
            'incomplete' => [['D', '111', 50], ['K', '411', 50]],
            'reconciliation' => [['D', '111', 100], ['K', '411', 90], ['K', '213', 10]],
            'unmapped_account' => [['D', '111', 100], ['K', 'UNKNOWN', 100]],
            'invalid_entry' => [['D', '111', 100], ['K', '411', 100], ['D', '414', 0]],
        };
        $this->journal('P', $lines);
        $before = $this->state();
        $data = $this->data();
        $this->assertSame(0, $data['net']);
        $this->assertSame(1, $data['coverage']['flagged_count']);
        $this->assertSame(100, $data['coverage']['excluded_receipts']);
        $this->assertSame($problem, $data['coverage']['diagnostics'][0]['status']);
        $this->assertSame($problem === 'missing' ? 1 : 0, $data['coverage']['missing_count']);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Sebagian pendapatan belum tersedia.')->assertDontSee(AdminRevenueAnalyticsService::ISSUES[$problem]);
        $this->assertSame($before, $this->state());
    }

    public function test_legacy_only_is_missing_coverage_instead_of_becoming_new_payment_revenue(): void
    {
        $this->payment('P', 100);
        $this->journal('TRX-P', [['D', '111', 100], ['K', '411', 100]], 'revenue');
        $data = $this->data();
        $this->assertSame(0, $data['net']);
        $this->assertSame(1, $data['coverage']['missing_count']);
        $this->assertSame(1, $data['coverage']['legacy_count']);
        $this->assertSame(2, $data['coverage']['diagnostics'][0]['legacy_rows']);
    }

    public function test_missing_or_wrong_account_metadata_is_visible_and_never_assumed_to_be_revenue(): void
    {
        DB::table('coas')->where('kode_akun', '411')->update(['tipe' => 'aset']);
        DB::table('coas')->where('kode_akun', '413')->delete();
        $this->paid('P', 100, [['K', '411', 100]]);
        $data = $this->data();
        $this->assertSame(0, $data['net']);
        $this->assertCount(2, $data['account_warnings']);
        $this->assertSame('unmapped_account', $data['coverage']['diagnostics'][0]['status']);
    }

    public function test_negative_revenue_and_discount_reversals_are_signed_and_render_without_negative_widths(): void
    {
        $this->paid('NEG', 100, [['D', '411', 20], ['K', '212', 120]]);
        $data = $this->data();
        $this->assertSame(-20, $data['net']);
        $this->assertSame(0, $data['coverage']['difference']);
        $html = $this->get(route('admin.dashboard'))->assertOk()->assertSee('Rp -20')->getContent();
        $this->assertDoesNotMatchRegularExpression('/width:\\s*-/', $html);
        $this->assertStringNotContainsString('NaN', $html);
        $this->assertStringNotContainsString('INF', $html);
        $this->paid('REV', 100, [['K', '411', 90], ['K', '414', 10]]);
        $data = $this->data();
        $this->assertSame(-10, $data['discount']);
        $this->assertSame(80, $data['net']);
        $this->assertSame(0, $data['coverage']['difference']);
    }

    public function test_zero_pharmacy_share_and_empty_datasets_are_safe(): void
    {
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Belum ada pendapatan dalam 7 hari terakhir.')->assertSee('Tren Pendapatan Apotek — 7 Hari Terakhir')->assertSee('Konsultasi per Dokter Bulan Ini');
        $this->assertSame(0, $this->data()['net']);
        $this->paid('P', 100, [['K', '212', 100]]);
        $data = $this->data();
        $this->assertSame(1, $data['coverage']['covered_count']);
        $this->assertSame(0, $data['net']);
        $this->assertSame(0, $data['coverage']['difference']);
    }

    public function test_amounts_remain_exact_integer_rupiah_above_a_32_bit_aggregate(): void
    {
        $this->paid('A', 2000000001, [['K', '411', 2000000001]]);
        $this->paid('B', 2000000002, [['K', '411', 2000000002]]);
        $this->assertSame(4000000003, $this->data()['net']);
    }

    public function test_query_count_is_bounded_and_diagnostic_list_is_capped(): void
    {
        $this->paid('BASE', 100, [['K', '411', 100]]);
        $this->data();
        DB::enableQueryLog();
        $this->data();
        $baseline = count(DB::getQueryLog());
        DB::disableQueryLog();
        foreach (range(1, 40) as $i) {
            $this->paid('OK'.$i, 100, [['K', '411', 100]]);
            $this->payment('MISSING'.$i, 100);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = $this->data();
        $expanded = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($baseline, $expanded);
        $this->assertLessThanOrEqual(7, $expanded);
        $this->assertSame(40, $data['coverage']['flagged_count']);
        $this->assertSame(41, $data['coverage']['covered_count']);
        $this->assertCount(10, $data['coverage']['diagnostics']);
    }

    public function test_actual_account_name_is_used_without_reinterpreting_historical_clinical_items(): void
    {
        DB::table('coas')->where('kode_akun', '412')->update(['nama_akun' => 'Konsultasi dan Jasa Tercatat']);
        DB::table('items')->insert(['id_item' => 'JSA002', 'nama_item' => 'TINDAKAN', 'tipe_item' => 'jasa', 'kode_akun_pendapatan' => '418']);
        $this->paid('P', 100, [['K', '412', 100]]);
        $data = $this->data();
        $this->assertSame('Konsultasi dan Jasa Tercatat', $data['categories'][1]['name']);
        $this->assertSame(100, $data['categories'][1]['amount']);
        $this->assertSame(0, $data['categories'][6]['amount']);
        $this->assertCount(1, $data['account_warnings']);
    }

    public function test_a_fully_duplicated_balanced_journal_set_is_not_accepted(): void
    {
        $this->paid('P', 100, [['K', '411', 100]]);
        $this->journal('P', [['D', '111', 100], ['K', '411', 100]]);
        $data = $this->data();
        $this->assertSame(0, $data['net']);
        // The fixture is deliberately duplicated, but persisted rows cannot prove its cause.
        // What is provable is that recognition exceeds the actual customer payment.
        $this->assertSame('incomplete', $data['coverage']['diagnostics'][0]['status']);
        $this->assertSame(200, $data['coverage']['diagnostics'][0]['debits']);
        $this->assertSame(200, $data['coverage']['diagnostics'][0]['credits']);
        $this->assertSame(-100, $data['coverage']['diagnostics'][0]['difference']);
        $this->assertSame(100, $data['coverage']['excluded_receipts']);
    }

    public static function splitRevenueAmounts(): array
    {
        return ['different amounts' => [40, 60], 'equal amounts' => [50, 50]];
    }

    #[DataProvider('splitRevenueAmounts')]
    public function test_legitimate_repeated_revenue_lines_are_aggregated(int $first, int $second): void
    {
        $this->paid('SPLIT', 100, [['K', '411', $first], ['K', '411', $second]]);
        $before = $this->state();
        $data = $this->data();
        $this->assertSame(100, $data['categories'][0]['amount']);
        $this->assertSame(100, $data['net']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 100], $data['series'][0]['values']);
        $this->assertSame(1, $data['coverage']['covered_count']);
        $this->assertSame(0, $data['coverage']['flagged_count']);
        $this->assertSame([], $data['coverage']['diagnostics']);
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('Sebagian pendapatan belum tersedia.');
        $this->assertSame($before, $this->state());
    }

    public function test_identical_balanced_split_sets_are_not_guessed_to_be_duplicate_events(): void
    {
        $this->payment('SPLIT', 100);
        $this->journal('SPLIT', [['D', '111', 50], ['K', '411', 50], ['D', '111', 50], ['K', '411', 50]]);
        $data = $this->data();
        $this->assertSame(100, $data['net']);
        $this->assertSame(1, $data['coverage']['covered_count']);
        $this->assertSame(0, $data['coverage']['difference']);
    }

    public function test_doubled_revenue_is_flagged_by_reconciliation_even_when_balanced(): void
    {
        DB::table('coas')->insert(['kode_akun' => '213', 'nama_akun' => 'Other liability', 'tipe' => 'kewajiban']);
        $this->paid('P', 100, [['K', '411', 100]]);
        $this->journal('P', [['D', '213', 100], ['K', '411', 100]]);
        $before = $this->state();
        $data = $this->data();
        $this->assertSame(0, $data['net']);
        $this->assertSame(1, $data['coverage']['flagged_count']);
        $diagnostic = $data['coverage']['diagnostics'][0];
        $this->assertSame('reconciliation', $diagnostic['status']);
        $this->assertSame(200, $diagnostic['debits']);
        $this->assertSame(200, $diagnostic['credits']);
        $this->assertSame(-100, $diagnostic['difference']);
        $this->assertSame($before, $this->state());
    }

    public function test_repeated_assets_discounts_and_doctor_liability_preserve_signed_totals(): void
    {
        $this->payment('SPLIT', 100);
        $this->journal('SPLIT', [
            ['D', '111', 40], ['D', '111', 60],
            ['K', '411', 60], ['K', '411', 20],
            ['D', '414', 4], ['D', '414', 6],
            ['K', '212', 10], ['K', '212', 20],
        ]);
        $data = $this->data();
        $this->assertSame(80, $data['recorded']);
        $this->assertSame(10, $data['discount']);
        $this->assertSame(70, $data['net']);
        $this->assertSame(30, $data['coverage']['doctor_liability']);
        $this->assertSame(100, $data['coverage']['covered_receipts']);
        $this->assertSame(0, $data['coverage']['difference']);
        $this->assertSame(-10, $data['series'][8]['values'][6]);
    }

    public function test_ten_payment_dashboard_payload_is_unchanged_when_journal_lines_are_split(): void
    {
        foreach (range(0, 9) as $index) {
            $this->paid('P'.$index, 1000 + $index, [
                ['K', '411', 600 + $index], ['K', '412', 110],
                ['K', '212', 300], ['D', '414', 10],
            ], '2026-10-'.(24 + $index % 7).' 12:00:00', $index % 2 ? 'qris' : 'cash');
        }
        $service = app(AdminDashboardAnalyticsService::class);
        $before = $service->dashboardData();
        $this->assertSame(10, $before['revenueAnalytics']['coverage']['covered_count']);
        foreach (DB::table('jurnal_entries')->get() as $row) {
            $first = intdiv($row->nominal, 2);
            DB::table('jurnal_entries')->where('id', $row->id)->update(['nominal' => $first]);
            $second = (array) $row;
            unset($second['id']);
            $second['nominal'] = $row->nominal - $first;
            DB::table('jurnal_entries')->insert($second);
        }
        $this->assertSame($before, $service->dashboardData());
    }

    public static function invalidSplitGroups(): array
    {
        return [
            'unbalanced' => ['unbalanced', [['D', '111', 100], ['K', '411', 40], ['K', '411', 59]]],
            'balanced but unreconciled' => ['reconciliation', [['D', '111', 100], ['K', '411', 40], ['K', '411', 50], ['K', '213', 10]]],
        ];
    }

    #[DataProvider('invalidSplitGroups')]
    public function test_invalid_repeated_line_groups_still_have_evidence_based_warnings(string $status, array $lines): void
    {
        DB::table('coas')->insert(['kode_akun' => '213', 'nama_akun' => 'Other liability', 'tipe' => 'kewajiban']);
        $this->payment('SPLIT', 100);
        $this->journal('SPLIT', $lines);
        $before = $this->state();
        $data = $this->data();
        $this->assertSame(0, $data['net']);
        $this->assertSame(1, $data['coverage']['flagged_count']);
        $this->assertSame($status, $data['coverage']['diagnostics'][0]['status']);
        $this->assertSame($before, $this->state());
    }

    public function test_non_revenue_liability_only_journal_cannot_masquerade_as_pharmacy_revenue(): void
    {
        DB::table('coas')->insert(['kode_akun' => '213', 'nama_akun' => 'Other liability', 'tipe' => 'kewajiban']);
        $this->paid('P', 100, [['K', '213', 100]]);
        $this->assertSame('incomplete', $this->data()['coverage']['diagnostics'][0]['status']);
    }

    public function test_headless_dashboard_is_responsive_and_all_financial_values_are_accessible(): void
    {
        $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
        $manifestPath = public_path('build/manifest.json');
        if (! is_executable($chrome) || ! is_file($manifestPath)) {
            $this->markTestSkipped('Local Chrome and compiled application CSS are required.');
        }
        $this->paid('GOOD', 135000, [['K', '411', 100000], ['K', '412', 18000], ['K', '212', 27000], ['D', '414', 10000]]);
        $this->payment('MISSING-JOURNAL', 100);
        DB::table('coas')->insert(['kode_akun' => '450', 'nama_akun' => 'Pendapatan tambahan yang perlu ditampilkan secara lengkap', 'tipe' => 'pendapatan']);
        $this->paid('OTHER', 100, [['K', '450', 100]]);
        $this->paid('NEG', 100, [['D', '418', 20], ['K', '212', 120]]);
        $before = $this->state();
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $html = preg_replace('/<script\b[^>]*\bsrc=[^>]*>[\s\S]*?<\/script>/i', '', $html);
        $html = preg_replace('/<(?:link|img)\b[^>]*>/i', '', $html);
        $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $html = str_replace('</head>', '<style>'.$css.'</style></head>', $html);
        $probe = <<<'JS'
<script>
(async () => {
    const output=document.createElement('pre');output.id='revenue-browser-result';output.hidden=true;document.body.appendChild(output);
    const checks=[];
    const check=(name,ok)=>{if(!ok)throw Error(name);checks.push(name);};
    try{
        await new Promise(resolve=>setTimeout(resolve,0));
        const root=document.querySelector('[data-admin-revenue-analytics]');
        const chart=root.querySelector('[data-revenue-trend-chart]');
        const main=document.querySelector('main');
        check('one pharmacy revenue chart',document.querySelectorAll('[data-revenue-trend-chart]').length===1&&!document.querySelector('[data-sales-trend-chart]'));
        check('new chart is accessible',chart.getAttribute('role')==='img'&&!!chart.querySelector('desc'));
        check('daily table removed',!root.querySelector('[data-revenue-trend-values]')&&!root.textContent.includes('Rincian harian'));
        check('seven daily tooltip values retained',chart.querySelectorAll('circle title').length===7&&chart.querySelectorAll('polyline').length===1);
        check('simple incomplete-data notice without technical diagnostics',!root.textContent.includes('MISSING-JOURNAL')&&!!root.querySelector('[data-revenue-coverage-warning]'));
        check('business categories without account codes',root.textContent.includes('Lainnya')&&!root.textContent.includes('450')&&!root.textContent.includes('MDR')&&!root.querySelector('[aria-label="Legenda akun"]'));
        check('no negative-width bars',![...root.querySelectorAll('[style]')].some(node=>/width:\s*-/.test(node.getAttribute('style'))));
        check('no invalid SVG coordinate',![...chart.querySelectorAll('polyline')].some(node=>/NaN|Infinity/.test(node.getAttribute('points'))));
        check('chart fits viewport',chart.getBoundingClientRect().right<=window.innerWidth+1&&chart.getBoundingClientRect().left>=0);
        check('main content has no horizontal page overflow',main.scrollWidth<=main.clientWidth+1);
        check('page does not overflow viewport',document.documentElement.scrollWidth<=window.innerWidth+1);
        const registration=document.querySelector('[data-registration-trend-chart]');
        check('registration chart is separate and continuous',!!registration&&registration!==chart&&registration.querySelectorAll('circle title').length===7);
        check('registration selector has three real server periods',document.querySelectorAll('#registration-period option').length===3&&document.querySelector('[data-registration-period-form]').method==='get');
        check('registration chart fits viewport',registration.getBoundingClientRect().right<=window.innerWidth+1&&registration.getBoundingClientRect().height>=150);
        check('composition renders without Blade syntax',!root.textContent.includes('@if')&&!root.textContent.includes('@endif')&&root.textContent.includes('Layanan Medis'));
        check('dashboard sections follow business order',registration.getBoundingClientRect().top<chart.getBoundingClientRect().top&&chart.getBoundingClientRect().top<document.querySelector('[data-doctor-consultations]').getBoundingClientRect().top);
        output.textContent=JSON.stringify({ok:true,checks,width:window.innerWidth});
    }catch(error){output.textContent=JSON.stringify({ok:false,error:error.stack,checks,width:window.innerWidth});}
})();
</script>
JS;
        $html = str_replace('</body>', $probe.'</body>', $html);
        $directory = sys_get_temp_dir().'/kamarifarma-revenue-browser-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            file_put_contents($directory.'/fixture.html', $html);
            $chromeProcess = new \Symfony\Component\Process\Process([
                $chrome, '--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--no-default-browser-check',
                '--user-data-dir='.$directory.'/profile', '--remote-debugging-port=0', 'about:blank',
            ]);
            $chromeProcess->start();
            try {
                $portFile = $directory.'/profile/DevToolsActivePort';
                for ($attempt = 0; $attempt < 150 && ! is_file($portFile); $attempt++) {
                    usleep(20000);
                }
                $this->assertFileExists($portFile);
                $port = trim(file($portFile)[0]);
                foreach ([360, 390, 768, 1280] as $width) {
                    $arguments = ['node', base_path('tests/Browser/revenue-dashboard.mjs'), $port, $directory.'/fixture.html', (string) $width];
                    if ($artifacts = getenv('KAMARI_DASHBOARD_BROWSER_ARTIFACTS')) {
                        $arguments[] = $artifacts.'/dashboard-'.$width.'.png';
                    }
                    $process = new \Symfony\Component\Process\Process([
                        ...$arguments,
                    ]);
                    $process->setTimeout(20);
                    $process->mustRun();
                    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                    $this->assertTrue($result['ok'], json_encode($result));
                    $this->assertSame($width, $result['width']);
                    $this->assertCount(16, $result['checks']);
                }
            } finally {
                $chromeProcess->stop();
            }
            $this->assertSame($before, $this->state());
        } finally {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($directory);
        }
    }

    private function start(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-10-24', 'Asia/Jakarta');
    }

    private function data(): array
    {
        return app(AdminDashboardAnalyticsService::class)->dashboardData()['revenueAnalytics'];
    }

    private function payment(string $id, int $amount, ?string $date = '2026-10-30 12:00:00', string $method = 'cash', string $status = 'paid_by_customer', ?string $transaction = null, ?string $created = '2026-10-30 12:00:00'): void
    {
        $transaction ??= 'TRX-'.$id;
        DB::table('transaksi_penjualans')->insertOrIgnore(['id_transaksi' => $transaction, 'no_transaksi' => $transaction, 'tgl_transaksi' => '2026-10-30']);
        DB::table('pembayarans')->insert(['id_pembayaran' => $id, 'id_transaksi' => $transaction, 'tgl_pembayaran' => $date, 'metode_pembayaran' => $method, 'status_pembayaran' => $status, 'gross_amount' => $amount, 'net_amount' => $amount, 'created_at' => $created]);
    }

    private function paid(string $id, int $amount, array $credits, ?string $date = '2026-10-30 12:00:00', string $method = 'cash', string $status = 'paid_by_customer', ?string $transaction = null, ?string $created = '2026-10-30 12:00:00'): void
    {
        $this->payment($id, $amount, $date, $method, $status, $transaction, $created);
        $this->journal($id, array_merge([['D', $method === 'qris' ? '113' : '111', $amount]], $credits));
    }

    private function journal(string $id, array $lines, string $type = 'payment'): void
    {
        foreach ($lines as [$side,$account,$amount]) {
            DB::table('jurnal_entries')->insert(['tgl_jurnal' => '2025-01-01', 'ref_type' => $type, 'ref_id' => $id, 'kode_akun' => $account, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'keterangan' => 'Description must not affect accounting classification']);
        }
    }

    private function state(): string
    {
        return json_encode([DB::table('jurnal_entries')->orderBy('id')->get(), DB::table('pembayarans')->orderBy('id_pembayaran')->get(), DB::table('transaksi_penjualans')->orderBy('id_transaksi')->get()], JSON_THROW_ON_ERROR);
    }
}
