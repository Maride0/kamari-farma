<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\PrescriptionPickupQueue;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\RacikanIngredientImportService;
use App\Services\Kasir\RacikanPosComponentService;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use App\Services\TransaksiPostingService;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RacikanConcurrencyReleaseTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    private TransaksiPenjualan $trx;

    private EResep $prescription;

    private Item $medicine;

    private Item $packaging;

    private ItemUnit $sheet;

    private EResepRacikan $group;

    private EResepRacikanIngredient $ingredient;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas / Bank', '411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi',
            '414' => 'Potongan Penjualan', '212' => 'Utang Jasa Dokter', '511' => 'Beban Komisi Dokter',
            '213' => 'PPN Keluaran', '113' => 'Dana QRIS dalam Settlement', '521' => 'Beban MDR QRIS'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => (string) $code], ['nama_akun' => $name, 'tipe' => 'pendapatan']);
        }
        $this->seed(RacikanPosMasterSeeder::class);
        Item::findOrFail('JSA010')->update(['harga_default' => 5000, 'stok' => 123]);
        $this->packaging = Item::findOrFail('ITM005');
        $this->packaging->update(['harga_default' => 200, 'stok' => 1000]);
        $this->sheet = $this->packaging->itemUnits()->firstOrFail();
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active', 'email_verified_at' => now()]);
        Kasir::create(['id_kasir' => 'KS-R3', 'user_id' => $user->id, 'shift_jaga' => 1]);
        $this->actingAs($user);
        Pasien::create(['id_pasien' => 'PS-R3', 'no_rm' => 'RM-R3', 'nama_pasien' => 'Racikan patient',
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $this->trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-R3', 'no_transaksi' => 'TRX-R3',
            'id_kasir' => 'KS-R3', 'tgl_transaksi' => today(), 'subtotal' => 0, 'diskon' => 0, 'total' => 0]);
        $this->prescription = EResep::create(['id_eresep' => 'ER-R3', 'id_pasien' => 'PS-R3', 'tgl_eresep' => today()]);
        $this->prescription->forceFill(['source' => 'external', 'status_eresep' => 'final'])->save();
        $this->medicine = Item::create(['id_item' => 'OB-R3', 'nama_item' => 'Paracetamol', 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 1000, 'kode_akun_pendapatan' => '411', 'is_active' => true]);
        $this->unit($this->medicine, 'tablet', 1, true);
        $this->group = $this->group('RAC-A');
        $this->ingredient = $this->group->ingredients()->firstOrFail();
    }

    private function purchase(): void
    {
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');

    }

    private function choice(): array
    {
        return ['mode' => 'manual', 'id_item' => 'ITM005', 'item_unit_id' => $this->sheet->id, 'qty' => 10,
            'expected_packaging' => str_repeat('0', 64)];
    }

    public function test_ingredient_and_fee_retries_preserve_distinct_sources(): void
    {
        $this->group('RAC-B');
        $this->purchase();
        for ($i = 0; $i < 3; $i++) {
            app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
            app(RacikanPosComponentService::class)->synchronize($this->trx);
        }
        $this->assertSame(2, $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->count());
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'fee')->count());
        $this->assertSame(2, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
    }

    #[DataProvider('mutations')]
    public function test_stale_transaction_object_cannot_bypass_finalization(string $operation): void
    {
        $this->purchase();
        $stale = $this->trx->fresh()->load('detailTransaksis', 'racikanPosGroups');
        app(TransaksiPostingService::class)->finalize($this->trx);
        $before = $this->trx->detailTransaksis()->get()->toArray();
        try {
            match ($operation) {
                'import' => app(RacikanIngredientImportService::class)->import($stale, 'ER-R3'),
                'manual' => app(RacikanIngredientImportService::class)->import($stale, 'ER-R3', [$this->ingredient->id => ['item_unit_id' => $this->sheet->id, 'qty' => 1]]),
                'packaging' => app(RacikanPosComponentService::class)->resolvePackaging($stale, 'RAC-A', $this->choice()),
                'fee' => app(RacikanPosComponentService::class)->synchronize($stale),
                'remove' => app(RacikanPosComponentService::class)->removeGroup($stale, 'RAC-A'),
            };
            $this->fail('Finalized mutation accepted.');
        } catch (\RuntimeException) {
            $this->assertSame($before, $this->trx->detailTransaksis()->get()->toArray());
            $this->assertSame(995, $this->medicine->refresh()->stok);
            $this->assertSame(990, $this->packaging->refresh()->stok);
        }
    }

    public static function mutations(): array
    {
        return array_map(fn ($s) => [$s], ['import', 'manual', 'packaging', 'fee', 'remove']);
    }

    public function test_identical_stale_packaging_request_reuses_row_but_conflicting_request_rejects(): void
    {
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        $choice = $this->choice();
        $url = route('kasir.pos.racikan.packaging', ['TRX-R3', 'RAC-A']);
        $this->postJson($url, $choice)->assertUnprocessable();
        $id = $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->sole()->id_detail;
        $this->postJson($url, $choice)->assertUnprocessable();
        $choice['qty'] = 9;
        $this->postJson($url, $choice)->assertUnprocessable();
        $row = $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->sole();
        $this->assertSame($id, $row->id_detail);
        $this->assertSame(10, $row->qty);
    }

    public function test_retired_packaging_http_rejects_without_any_selection_payload(): void
    {
        $this->purchase();
        $choice = $this->choice();
        unset($choice['expected_packaging']);
        $this->postJson(route('kasir.pos.racikan.packaging', ['TRX-R3', 'RAC-A']), $choice)->assertUnprocessable()->assertJsonValidationErrors('racikan');
    }

    public function test_rejected_removal_preserves_rows_through_packaging_and_import_retry(): void
    {
        $this->purchase();
        $choice = $this->choice();
        $before = $this->trx->detailTransaksis()->get()->toArray();
        $this->postJson(route('kasir.pos.racikan.remove', [$this->trx, 'RAC-A']))->assertUnprocessable();
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        app(RacikanPosComponentService::class)->synchronize($this->trx);
        $this->postJson(route('kasir.pos.racikan.packaging', ['TRX-R3', 'RAC-A']), $choice)->assertUnprocessable();
        $this->assertSame($before, $this->trx->detailTransaksis()->get()->toArray());
        $this->assertFalse($this->trx->racikanPosGroups()->sole()->is_removed);
    }

    public function test_rejected_removal_keeps_both_groups_at_finalization(): void
    {
        $this->group('RAC-B');
        $this->purchase();
        $this->postJson(route('kasir.pos.racikan.remove', [$this->trx, 'RAC-A']))->assertUnprocessable();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(990, $this->medicine->refresh()->stok);
        $this->assertSame(980, $this->packaging->refresh()->stok);
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'fee')->count());
    }

    public function test_stock_snapshots_survive_unit_changes_and_finalization_retry(): void
    {
        $strip = $this->unit($this->medicine, 'strip', 10, false);
        $bundle = $this->unit($this->packaging, 'bundle', 10, false);
        $this->ingredient->update(['satuan_snapshot' => 'mg', 'qty' => 250]);
        $base = $this->medicine->itemUnits()->where('factor_to_base', 1)->sole();
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3', [$this->ingredient->id => ['item_unit_id' => $base->id, 'qty' => 20]]);
        $base->update(['factor_to_base' => 12]);

        $strip->update(['factor_to_base' => 12]);
        $this->sheet->update(['factor_to_base' => 12]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(980, $this->medicine->refresh()->stok);
        $this->assertSame(990, $this->packaging->refresh()->stok);
        $this->assertSame(123, Item::find('JSA010')->stok);
    }

    #[DataProvider('paymentMethods')]
    public function test_incomplete_racikan_cannot_initiate_payment(string $method): void
    {
        $this->ingredient->update(['satuan_snapshot' => 'mg']);
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        try {
            if ($method === 'payCash') {
                app(PaymentService::class)->payCash('TRX-R3', $this->cashTenderFor('TRX-R3'));
            } else {
                app(PaymentService::class)->payQris('TRX-R3');
            }
            $this->fail('Incomplete payment accepted.');
        } catch (\RuntimeException) {
            $this->assertNull($this->trx->refresh()->finalized_at);
            $this->assertDatabaseCount('pembayarans', 0);
            $this->assertDatabaseCount('jurnal_entries', 0);
            $this->assertDatabaseCount('prescription_pickup_queues', 0);
            $this->assertSame(1000, $this->medicine->refresh()->stok);
        }
    }

    public static function paymentMethods(): array
    {
        return [['payCash'], ['payQris']];
    }

    public function test_cash_reconciliation_retries_preserve_one_payment_journal_and_queue(): void
    {
        $this->purchase();
        $first = app(PaymentService::class)->payCash('TRX-R3', $this->cashTenderFor('TRX-R3'));
        $count = \App\Models\JurnalEntry::count();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame($first->id_pembayaran, app(PaymentService::class)->payCash('TRX-R3', $this->cashTenderFor('TRX-R3'))->id_pembayaran);
            app(\App\Services\PharmacyPickupQueueService::class)->ensureForPaidTransaction($this->trx);
        }
        $this->assertDatabaseCount('pembayarans', 1);
        $this->assertSame($count, \App\Models\JurnalEntry::count());
        $this->assertDatabaseCount('prescription_pickup_queues', 1);
        $this->assertSame(995, $this->medicine->refresh()->stok);
    }

    public function test_qris_initiation_callback_recovery_and_late_status_are_idempotent(): void
    {
        $this->purchase();
        $fake = \Mockery::mock(\App\Services\MidtransHttpClient::class);
        $fake->shouldReceive('createSnapTransaction')->once()->andReturn(['snap_token' => 'R5-token', 'raw' => []]);
        $this->app->instance(\App\Services\MidtransHttpClient::class, $fake);
        $first = app(PaymentService::class)->payQris('TRX-R3');
        $this->assertSame($first->id_pembayaran, app(PaymentService::class)->payQris('TRX-R3')->id_pembayaran);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
        $payload = ['order_id' => $first->order_id, 'transaction_status' => 'settlement', 'gross_amount' => '12000'];
        app(MidtransWebhookService::class)->handle($payload);
        $count = \App\Models\JurnalEntry::count();
        app(MidtransWebhookService::class)->handle($payload);
        app(PaymentService::class)->syncQrisStatus('TRX-R3');
        $payload['transaction_status'] = 'pending';
        app(MidtransWebhookService::class)->handle($payload);
        $this->assertDatabaseCount('pembayarans', 1);
        $this->assertSame($count, \App\Models\JurnalEntry::count());
        $this->assertDatabaseCount('prescription_pickup_queues', 1);
        $this->assertSame('paid', $this->trx->refresh()->status_pembayaran);
        $this->assertSame('paid_by_customer', $first->refresh()->status_pembayaran);
        $this->assertSame(995, $this->medicine->refresh()->stok);
        try {
            app(PaymentService::class)->payCash('TRX-R3', $this->cashTenderFor('TRX-R3'));
            $this->fail('Second successful method accepted.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('pembayarans', 1);
        }
    }

    public function test_stale_direct_settlement_preserves_bank_settled_payment_and_original_amount(): void
    {
        $this->purchase();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $payment = Pembayaran::create(['id_pembayaran' => 'R5-P', 'id_transaksi' => 'TRX-R3', 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 12000]);
        $stale = $payment->fresh();
        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '12000']);
        app(\App\Services\SettlementService::class)->markSettled($payment->refresh());
        $count = \App\Models\JurnalEntry::count();
        $result = app(PaymentService::class)->handleMidtransSettlement($stale, ['gross_amount' => '1']);
        $this->assertSame('settled_to_bank', $result->status_pembayaran);
        $this->assertSame(12000, $result->gross_amount);
        $this->assertSame($count, \App\Models\JurnalEntry::count());
    }

    public function test_pharmacist_duplicate_and_stale_transitions_preserve_timestamps(): void
    {
        $this->purchase();
        app(PaymentService::class)->payCash('TRX-R3', $this->cashTenderFor('TRX-R3'));
        $queue = PrescriptionPickupQueue::sole();
        $stale = $queue->fresh();
        $actor = User::factory()->create(['role' => 'apoteker', 'status' => 'active']);
        $service = app(\App\Services\PharmacyPickupQueueService::class);
        $service->transition($queue, 'preparing', $actor->id);
        $timestamp = $queue->refresh()->preparing_at;
        try {
            $service->transition($stale, 'preparing', $actor->id);
            $this->fail('Duplicate transition accepted.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertTrue($queue->refresh()->preparing_at->equalTo($timestamp));
        }
        $service->transition($queue, 'ready', $actor->id);
        try {
            $service->transition($stale, 'preparing', $actor->id);
            $this->fail('Stale transition accepted.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame('ready', $queue->refresh()->status);
        }
    }

    #[DataProvider('masterFailures')]
    public function test_release_validator_and_operational_import_reject_fee_misconfiguration(string $case): void
    {
        $fee = Item::find('JSA010');
        match ($case) {
            'missing' => $fee->delete(), 'zero' => $fee->update(['harga_default' => 0]),
            'inactive' => $fee->update(['is_active' => false]), 'type' => $fee->update(['tipe_item' => 'obat']),
            'units' => $fee->itemUnits()->delete(), 'account' => Coa::find('415')->update(['status' => 'nonaktif']),
        };
        $checks = app(\App\Services\RacikanReadinessService::class)->inspect();
        $this->assertSame('FAIL', collect($checks)->firstWhere('check', 'JSA010')['status']);
        $this->postJson(route('kasir.pos.racikan.import', 'TRX-R3'), ['id_eresep' => 'ER-R3'])->assertUnprocessable();
        $this->assertSame(0, $this->trx->detailTransaksis()->count());
    }

    public static function masterFailures(): array
    {
        return array_map(fn ($s) => [$s], ['missing', 'zero', 'inactive', 'type', 'units', 'account']);
    }

    public function test_read_only_release_command_passes_configured_masters_and_preserves_rows(): void
    {
        $before = [Item::all()->toArray(), ItemUnit::all()->toArray(), \App\Models\Setting::all()->toArray()];
        $this->artisan('racikan:check')->assertExitCode(0);
        $this->assertSame($before, [Item::all()->toArray(), ItemUnit::all()->toArray(), \App\Models\Setting::all()->toArray()]);
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_release_command_reports_zero_prices_and_stock_without_fixing_them(): void
    {
        Item::find('JSA010')->update(['harga_default' => 0]);
        $this->packaging->update(['harga_default' => 0, 'stok' => 0]);
        $this->artisan('racikan:check')->expectsOutputToContain('FAIL')->assertExitCode(1);
        $this->assertSame(0, Item::find('JSA010')->harga_default);
        $this->assertSame(0, $this->packaging->refresh()->stok);
    }

    #[DataProvider('packagingFailures')]
    public function test_invalid_packaging_configuration_is_bounded(string $case): void
    {
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        $choice = $this->choice();
        match ($case) {
            'obat' => $choice['id_item'] = 'OB-R3', 'jasa' => $choice['id_item'] = 'JSA010',
            'foreign unit' => $choice['item_unit_id'] = $this->medicine->itemUnits()->sole()->id,
            'zero price' => $this->packaging->update(['harga_default' => 0]),
            'stock' => $this->packaging->update(['stok' => 0]),
        };
        $this->postJson(route('kasir.pos.racikan.packaging', ['TRX-R3', 'RAC-A']), $choice)->assertUnprocessable()->assertDontSee('SQLSTATE');
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->count());
        $this->assertSame('ITM005', $this->trx->detailTransaksis()->where('racikan_component_type', 'packaging')->sole()->id_item);
    }

    public static function packagingFailures(): array
    {
        return array_map(fn ($s) => [$s], ['obat', 'jasa', 'foreign unit', 'zero price', 'stock']);
    }

    public function test_db_duplicate_failure_is_rolled_back_and_sanitized_at_http_boundary(): void
    {
        $error = new \Illuminate\Database\QueryException('sqlite', 'private SQL', [], new \PDOException('SQLSTATE[23000] unique conflict'));
        $fake = \Mockery::mock(RacikanIngredientImportService::class);
        $fake->shouldReceive('import')->once()->andThrow($error);
        $this->app->instance(RacikanIngredientImportService::class, $fake);
        $this->postJson(route('kasir.pos.racikan.import', 'TRX-R3'), ['id_eresep' => 'ER-R3'])->assertConflict()->assertDontSee('SQLSTATE')->assertDontSee('private SQL');
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_fee_uniqueness_remains_database_authoritative(): void
    {
        $this->purchase();
        $fee = $this->trx->detailTransaksis()->where('racikan_component_type', 'fee')->sole();
        $this->expectException(\Illuminate\Database\QueryException::class);
        $fee->replicate()->save();
    }

    public function test_required_indexes_and_restrict_foreign_keys_exist(): void
    {
        $checks = app(\App\Services\RacikanReadinessService::class)->inspect();
        $this->assertSame([], collect($checks)->where('status', 'FAIL')->all());
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('detail_transaksis', 'detail_racikan_fee_unique'));
    }

    public function test_referenced_clinical_group_deletion_is_restricted(): void
    {
        $this->purchase();
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->group->delete();
    }

    public function test_rollback_reapply_keeps_legacy_purchase_and_clinical_sources(): void
    {
        DetailTransaksi::create(['id_transaksi' => 'TRX-R3', 'id_item' => 'OB-R3', 'source' => 'manual', 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => '411']);
        $r3 = require database_path('migrations/2026_10_06_010000_create_racikan_pos_groups.php');
        $r1 = require database_path('migrations/2026_10_06_000000_add_racikan_pos_provenance_foundation.php');
        $r3->down();
        $r1->down();
        $this->assertDatabaseCount('detail_transaksis', 1);
        $this->assertDatabaseCount('e_resep_racikan_ingredients', 1);
        $r1->up();
        $r3->up();
        $this->assertNull(DetailTransaksi::sole()->e_resep_racikan_ingredient_id);
        $this->assertSame(1000, DetailTransaksi::sole()->subtotal);
        $this->assertSame([], collect(app(\App\Services\RacikanReadinessService::class)->inspect())->where('status', 'FAIL')->all());
    }

    public function test_transition_reads_transaction_before_queue(): void
    {
        $this->purchase();
        app(PaymentService::class)->payCash('TRX-R3', $this->cashTenderFor('TRX-R3'));
        $queue = PrescriptionPickupQueue::sole();
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        app(\App\Services\PharmacyPickupQueueService::class)->transition($queue, 'preparing');
        $transaction = null;
        $queueRead = null;
        foreach ($queries as $index => $sql) {
            if ($transaction === null && str_contains($sql, 'from "transaksi_penjualans"')) {
                $transaction = $index;
            }
            if ($queueRead === null && str_contains($sql, 'from "prescription_pickup_queues"') && str_contains($sql, 'select *')) {
                $queueRead = $index;
            }
        }
        $this->assertNotNull($transaction);
        $this->assertNotNull($queueRead);
        $this->assertLessThan($queueRead, $transaction);
    }

    public function test_mariadb_104_migration_sql_compiles_without_live_connection(): void
    {
        $connection = new class(fn () => throw new \RuntimeException('Live PDO must not be called'), 'compilation_only', '', ['driver' => 'mysql']) extends \Illuminate\Database\MySqlConnection
        {
            public function isMaria()
            {
                return true;
            }

            public function getServerVersion(): string
            {
                return '10.4.28';
            }
        };
        $original = \Illuminate\Support\Facades\Schema::getFacadeRoot();
        \Illuminate\Support\Facades\Schema::swap($connection->getSchemaBuilder());
        try {
            $queries = $connection->pretend(function () {
                foreach (['2026_10_06_000000_add_racikan_pos_provenance_foundation.php', '2026_10_06_010000_create_racikan_pos_groups.php'] as $file) {
                    $migration = require database_path('migrations/'.$file);
                    $migration->up();
                }
                foreach (['2026_10_06_010000_create_racikan_pos_groups.php', '2026_10_06_000000_add_racikan_pos_provenance_foundation.php'] as $file) {
                    $migration = require database_path('migrations/'.$file);
                    $migration->down();
                }
            });
        } finally {
            \Illuminate\Support\Facades\Schema::swap($original);
        }
        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertStringContainsString('as (CASE WHEN racikan_component_type', $sql);
        $this->assertStringContainsString('`racikan_fee_slot` tinyint unsigned as (', $sql);
        $this->assertStringNotContainsString(' stored', $sql);
        $this->assertStringContainsString('on delete restrict', $sql);
        $this->assertStringContainsString('detail_racikan_fee_unique', $sql);
        $this->assertStringContainsString('drop table', $sql);
        file_put_contents('/private/tmp/kamarifarma-r5-mariadb-migrations.sql', $sql);
    }

    public function test_direct_settlement_cannot_bypass_unfinalized_racikan(): void
    {
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        $payment = Pembayaran::create(['id_pembayaran' => 'R5-INCOMPLETE', 'id_transaksi' => 'TRX-R3', 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 10000]);
        try {
            app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '10000']);
            $this->fail('Unfinalized settlement accepted.');
        } catch (\RuntimeException) {
            $this->assertSame('unpaid', $payment->refresh()->status_pembayaran);
            $this->assertNull($this->trx->refresh()->finalized_at);
            $this->assertDatabaseCount('jurnal_entries', 0);
            $this->assertDatabaseCount('prescription_pickup_queues', 0);
            $this->assertSame(1000, $this->medicine->refresh()->stok);
        }
    }

    public function test_relevant_master_lock_query_is_sorted_before_ingredient_locks(): void
    {
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        $item = null;
        $clinical = null;
        foreach ($queries as $index => $sql) {
            if ($item === null && str_contains($sql, 'select * from "items"') && str_contains($sql, 'order by "id_item" asc')) {
                $item = $index;
            }
            // The RME/RX claim mutex now precedes cart/master locks.
            if ($clinical === null && str_contains($sql, 'select * from "e_resep_racikan_ingredients"')) {
                $clinical = $index;
            }
        }
        $this->assertNotNull($item);
        $this->assertNotNull($clinical);
        $this->assertLessThan($clinical, $item);
    }

    public function test_direct_settlement_query_order_is_transaction_then_payment(): void
    {
        $this->purchase();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $payment = Pembayaran::create(['id_pembayaran' => 'R5-ORDER', 'id_transaksi' => 'TRX-R3', 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 12000]);
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        app(PaymentService::class)->handleMidtransSettlement($payment, ['gross_amount' => '12000']);
        $transaction = null;
        $paymentRead = null;
        foreach ($queries as $index => $sql) {
            if ($transaction === null && str_contains($sql, 'select * from "transaksi_penjualans"')) {
                $transaction = $index;
            }
            if ($paymentRead === null && str_contains($sql, 'select * from "pembayarans"')) {
                $paymentRead = $index;
            }
        }
        $this->assertNotNull($transaction);
        $this->assertNotNull($paymentRead);
        $this->assertLessThan($paymentRead, $transaction);
    }

    public function test_fresh_clinical_group_is_used_instead_of_stale_supplied_model(): void
    {
        $this->purchase();
        $staleGroup = $this->group->fresh()->load('eresep');
        $this->prescription->forceFill(['status_eresep' => 'draft'])->save();
        $this->expectException(\RuntimeException::class);
        app(RacikanPosComponentService::class)->selectGroups($this->trx, collect([$staleGroup]));
    }

    #[DataProvider('customerJournalMethods')]
    public function test_direct_customer_journal_cannot_post_incomplete_racikan(string $method, string $paymentMethod): void
    {
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        $payment = Pembayaran::create(['id_pembayaran' => 'R5-JOURNAL', 'id_transaksi' => 'TRX-R3', 'metode_pembayaran' => $paymentMethod, 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 10000, 'net_amount' => 10000]);
        try {
            app(\App\Services\PaymentJournalService::class)->{$method}($payment);
            $this->fail('Unfinalized journal accepted.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('jurnal_entries', 0);
            $this->assertDatabaseCount('prescription_pickup_queues', 0);
        }
    }

    public static function customerJournalMethods(): array
    {
        return [['postCustomerPayment', 'cash'], ['postQrisSettlement', 'qris']];
    }

    public function test_callback_cannot_repost_missing_journal_for_unfinalized_racikan(): void
    {
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        Pembayaran::create(['id_pembayaran' => 'R5-PAID', 'id_transaksi' => 'TRX-R3', 'order_id' => 'R5-PAID-ORDER', 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 10000, 'net_amount' => 10000]);
        try {
            app(MidtransWebhookService::class)->handle(['order_id' => 'R5-PAID-ORDER', 'transaction_status' => 'settlement', 'gross_amount' => '10000']);
            $this->fail('Unfinalized callback accepted.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('jurnal_entries', 0);
            $this->assertDatabaseCount('prescription_pickup_queues', 0);
        }
    }

    public function test_callback_ignores_payment_whose_method_no_longer_matches_order(): void
    {
        $this->purchase();
        app(TransaksiPostingService::class)->finalize($this->trx);
        Pembayaran::create(['id_pembayaran' => 'R5-CHANGED', 'id_transaksi' => 'TRX-R3', 'order_id' => 'R5-CHANGED-ORDER', 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'unpaid', 'gross_amount' => 12000]);
        $this->assertNull(app(MidtransWebhookService::class)->handle(['order_id' => 'R5-CHANGED-ORDER', 'transaction_status' => 'settlement', 'gross_amount' => '12000']));
        $this->assertDatabaseCount('jurnal_entries', 0);
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
    }

    public function test_payment_uses_racikan_type_and_revenue_snapshots_after_master_changes(): void
    {
        $this->purchase();
        app(TransaksiPostingService::class)->finalize($this->trx);
        Item::find('JSA010')->update(['tipe_item' => 'obat', 'harga_default' => 9999]);
        $this->medicine->update(['tipe_item' => 'jasa', 'harga_default' => 9999]);
        $this->packaging->update(['tipe_item' => 'obat', 'harga_default' => 9999]);
        $payment = app(PaymentService::class)->payCash('TRX-R3', $this->cashTenderFor('TRX-R3'));
        $entries = \App\Models\JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame(5000, (int) $entries->where('kode_akun', '415')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(5000, (int) $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(2000, (int) $entries->where('kode_akun', '416')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(12000, $payment->gross_amount);
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertDatabaseCount('prescription_pickup_queues', 1);
    }

    private function group(string $id): EResepRacikan
    {
        $group = EResepRacikan::create(['id_racikan' => $id, 'id_eresep' => 'ER-R3', 'nama_racikan' => 'Puyer '.$id,
            'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus', 'aturan_pakai' => '3 kali sehari', 'urutan' => 1]);
        EResepRacikanIngredient::create(['id_racikan' => $id, 'id_item' => 'OB-R3', 'nama_item_snapshot' => 'Paracetamol',
            'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'urutan' => 1]);

        return $group;
    }

    private function unit(Item $item, string $code, int $factor, bool $default): ItemUnit
    {
        $unit = Satuan::firstOrCreate(['kode' => $code], ['nama' => $code]);

        return ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => $factor, 'is_default' => $default]);
    }
}
