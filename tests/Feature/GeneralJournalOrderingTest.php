<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\LaporanAkuntansiController as AdminController;
use App\Http\Controllers\Kasir\LaporanAkuntansiController as CashierController;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class GeneralJournalOrderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new CoaSeeder())->run();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]));
    }

    public function test_later_transaction_stays_first_after_a_historical_child_insert(): void
    {
        $this->salesPair();
        $this->assertSame(['PAY-10', 'PAY-9'], $this->references());
        // Reproduce the bounded correction: existing account/amount changes and
        // a child ID greater than every row of the newer transaction.
        DB::table('jurnal_entries')->where('id', 39)->update(['nominal' => 80000]);
        $this->entry(50, 'payment', 'PAY-9', '418', 'K', 35000, '2026-10-12 09:00:00');
        $this->assertSame(['PAY-10', 'PAY-9'], $this->references());
        $before = $this->persistedAccounting();
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk();
        $response->assertSeeInOrder(['TRX-000010', 'TRX-000009']);
        $payload = $this->payload();
        $old = $payload['entriesByGroup']['payment|PAY-9'];
        $this->assertSame([42, 43, 39, 40, 41, 50], $old->pluck('id')->all());
        $this->assertSame(['113', '521', '412', '212', '417', '418'], $old->pluck('kode_akun')->all());
        $this->assertSame([249739, 1761, 80000, 120000, 16500, 35000], $old->pluck('nominal')->all());
        $this->assertSame(['debit' => 251500, 'credit' => 251500, 'balanced' => true], $payload['groupTotals']['payment|PAY-9']);
        $new = $payload['entriesByGroup']['payment|PAY-10'];
        $this->assertSame([47, 48, 44, 45, 46, 49], $new->pluck('id')->all());
        $this->assertSame(['113', '521', '412', '212', '417', '418'], $new->pluck('kode_akun')->all());
        $this->assertSame([249739, 1761, 80000, 120000, 16500, 35000], $new->pluck('nominal')->all());
        $this->assertSame($before, $this->persistedAccounting());
    }

    public function test_updating_child_timestamps_does_not_change_sales_chronology(): void
    {
        $this->salesPair();
        DB::table('jurnal_entries')->where('ref_id', 'PAY-9')
            ->update(['created_at' => '2026-10-12 10:00:00', 'updated_at' => '2026-10-12 10:00:00']);
        $before = $this->persistedAccounting();
        $this->assertSame(['PAY-10', 'PAY-9'], $this->references());
        $this->assertSame($before, $this->persistedAccounting());
    }

    public function test_same_payment_timestamp_uses_transaction_identity_as_deterministic_tie_breaker(): void
    {
        $this->salesPair();
        DB::table('pembayarans')->update(['tgl_pembayaran' => '2026-10-06 22:14:20']);
        $this->entry(50, 'payment', 'PAY-9', '418', 'K', 35000, '2026-10-12 09:00:00');
        $this->assertSame(['PAY-10', 'PAY-9'], $this->references());
    }

    public function test_payment_chronology_takes_precedence_over_displayed_reference(): void
    {
        $this->salesPair();
        DB::table('pembayarans')->where('id_pembayaran', 'PAY-9')->update(['tgl_pembayaran' => '2026-10-06 23:00:00']);
        $this->assertSame(['PAY-9', 'PAY-10'], $this->references());
    }

    public function test_legacy_sales_use_transaction_finalization_and_manual_events_use_original_posting(): void
    {
        $this->salesPair();
        DB::table('jurnal_entries')->delete();
        $this->entry(1, 'revenue', 'TRX-000009', '411', 'K', 1000, '2026-10-06 18:41:19');
        $this->entry(2, 'revenue', 'TRX-000010', '411', 'K', 1000, '2026-10-06 22:14:07');
        $this->entry(3, 'revenue', 'TRX-000009', '418', 'K', 1000, '2026-10-12 09:00:00');
        $this->assertSame(['TRX-000010', 'TRX-000009'], $this->references(['ref_type' => 'revenue']));

        $this->entry(4, 'adjustment', 'OLD-MANUAL', '411', 'K', 1000, '2026-10-06 12:00:00');
        $this->entry(5, 'adjustment', 'NEW-MANUAL', '418', 'K', 1000, '2026-10-06 13:00:00');
        $this->entry(6, 'adjustment', 'OLD-MANUAL', '418', 'K', 1000, '2026-10-12 09:00:00');
        // Even when the first posting is filtered out by account, its original
        // chronology is used instead of the matching correction's child ID/time.
        $this->assertSame(['TRX-000009', 'NEW-MANUAL', 'OLD-MANUAL'], $this->references(['kode_akun' => '418']));
    }

    public function test_admin_cashier_and_print_builders_have_identical_group_and_entry_order(): void
    {
        $this->salesPair();
        $this->entry(50, 'payment', 'PAY-9', '418', 'K', 35000, '2026-10-12 09:00:00');
        $admin = $this->payload(AdminController::class);
        $cashier = $this->payload(CashierController::class);
        $this->assertEquals($admin, $cashier);
        $method = new ReflectionMethod(AdminController::class, 'buildJurnalUmumPayload');
        $page = $method->invoke(app(AdminController::class), $this->filters(), true);
        $this->assertEquals($admin['groups']->all(), $page['groups']->items());
        $this->assertSame(['PAY-10', 'PAY-9'], $admin['groups']->pluck('ref_id')->all());
        // Cashier financial report routes are currently unavailable; verify the
        // inherited dataset without adding or exposing a new route.
    }

    public function test_date_account_type_and_search_filters_keep_the_stable_order(): void
    {
        $this->salesPair();
        $this->entry(50, 'payment', 'PAY-9', '418', 'K', 35000, '2026-10-12 09:00:00');
        $response = $this->get(route('admin.laporan.jurnal-umum', [
            'from' => '2026-10-06', 'to' => '2026-10-06', 'kode_akun' => '418', 'ref_type' => 'sales', 'q' => 'TRX-0000',
        ]))->assertOk();
        $this->assertSame(['PAY-10', 'PAY-9'], $response->viewData('groups')->pluck('ref_id')->all());
        foreach ($response->viewData('entriesByGroup') as $entries) {
            $this->assertSame(['418'], $entries->pluck('kode_akun')->all());
        }
        $empty = $this->get(route('admin.laporan.jurnal-umum', ['from' => '2026-10-07']))->assertOk();
        $this->assertSame(0, $empty->viewData('groups')->total());
        $one = $this->get(route('admin.laporan.jurnal-umum', ['q' => 'TRX-000009']))->assertOk();
        $this->assertSame(['PAY-9'], $one->viewData('groups')->pluck('ref_id')->all());
    }

    public function test_pagination_orders_all_groups_before_slicing_and_keeps_query_parameters(): void
    {
        for ($number = 1; $number <= 28; $number++) {
            $this->sale($number, sprintf('2026-10-06 12:%02d:00', $number));
            $this->entry(null, 'payment', 'PAY-'.$number, '111', 'D', 1000, '2026-10-06 12:00:00');
            $this->entry(null, 'payment', 'PAY-'.$number, '411', 'K', 1000, '2026-10-06 12:00:00');
        }
        $credit = DB::table('jurnal_entries')->where('ref_id', 'PAY-1')->where('kode_akun', '411')->first();
        DB::table('jurnal_entries')->where('id', $credit->id)->update(['nominal' => 500]);
        $this->entry(null, 'payment', 'PAY-1', '418', 'K', 500, '2026-10-12 09:00:00');
        $query = ['from' => '2026-10-06', 'to' => '2026-10-06', 'ref_type' => 'sales', 'q' => 'TRX-'];
        $first = $this->get(route('admin.laporan.jurnal-umum', $query))->assertOk()->viewData('groups');
        $this->assertSame(28, $first->total());
        $this->assertSame(25, $first->perPage());
        $this->assertSame(array_map(fn ($n) => 'PAY-'.$n, range(28, 4)), $first->pluck('ref_id')->all());
        $this->assertStringContainsString('ref_type=sales', $first->url(2));
        $this->assertStringContainsString('q=TRX-', $first->url(2));
        $second = $this->get(route('admin.laporan.jurnal-umum', $query + ['page' => 2]))->assertOk()->viewData('groups');
        $this->assertSame(['PAY-3', 'PAY-2', 'PAY-1'], $second->pluck('ref_id')->all());
    }

    private function salesPair(): void
    {
        $this->sale(9, '2026-10-06 18:41:46');
        $this->sale(10, '2026-10-06 22:14:20');
        foreach ([39 => ['412', 'K', 115000], 40 => ['212', 'K', 120000], 41 => ['417', 'K', 16500], 42 => ['113', 'D', 249739], 43 => ['521', 'D', 1761]] as $id => [$code, $side, $amount]) {
            $this->entry($id, 'payment', 'PAY-9', $code, $side, $amount, '2026-10-06 18:41:46');
        }
        foreach ([44 => ['412', 'K', 80000], 45 => ['212', 'K', 120000], 46 => ['417', 'K', 16500], 47 => ['113', 'D', 249739], 48 => ['521', 'D', 1761], 49 => ['418', 'K', 35000]] as $id => [$code, $side, $amount]) {
            $this->entry($id, 'payment', 'PAY-10', $code, $side, $amount, '2026-10-06 22:14:20');
        }
    }

    private function sale(int $number, string $paidAt): void
    {
        $id = sprintf('TRX-%06d', $number);
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => $id, 'no_transaksi' => $id, 'tgl_transaksi' => '2026-10-06', 'subtotal' => 251500, 'total' => 251500, 'diskon' => 0, 'status_pembayaran' => 'paid', 'finalized_at' => $paidAt, 'created_at' => $paidAt, 'updated_at' => $paidAt]);
        DB::table('pembayarans')->insert(['id_pembayaran' => 'PAY-'.$number, 'id_transaksi' => $id, 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 251500, 'net_amount' => 249739, 'fee_mdr' => 1761, 'mdr_amount' => 1761, 'tgl_pembayaran' => $paidAt, 'created_at' => $paidAt, 'updated_at' => $paidAt]);
    }

    private function entry(?int $id, string $type, string $reference, string $code, string $side, int $amount, string $created): void
    {
        $row = ['tgl_jurnal' => '2026-10-06', 'ref_type' => $type, 'ref_id' => $reference, 'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'keterangan' => 'Journal ordering fixture', 'assignment' => str_starts_with($reference, 'PAY-') ? sprintf('TRX-%06d', (int) substr($reference, 4)) : $reference, 'created_at' => $created, 'updated_at' => $created];
        if ($id !== null) {
            $row['id'] = $id;
        }
        DB::table('jurnal_entries')->insert($row);
    }

    private function filters(array $overrides = []): array
    {
        return array_replace(['from' => null, 'to' => null, 'q' => null, 'kode_akun' => null, 'ref_type' => null], $overrides);
    }

    private function payload(string $controller = AdminController::class, array $filters = []): array
    {
        return (new ReflectionMethod($controller, 'buildJurnalUmumPayload'))->invoke(app($controller), $this->filters($filters), false);
    }

    private function references(array $filters = []): array
    {
        return $this->payload(AdminController::class, $filters)['groups']->pluck('ref_id')->all();
    }

    private function persistedAccounting(): array
    {
        return array_map(fn ($table) => DB::table($table)->get()->map(fn ($row) => (array) $row)->all(), ['jurnal_entries', 'transaksi_penjualans', 'pembayarans']);
    }
}
