<?php

namespace Tests\Feature;

use App\Http\Controllers\Kasir\KasirPosController;
use App\Models\Coa;
use App\Models\Dokter;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\ItemService;
use App\Services\Kasir\RmeMaterialImportService;
use App\Services\LaboratoryRevenueService;
use App\Services\PaymentJournalService;
use App\Services\TransactionTotalService;
use Database\Seeders\CoaSeeder;
use Database\Seeders\ItemSeeder;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class SpuitLaboratoryRevenueClassificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new CoaSeeder)->run();
        (new ItemSeeder)->run();
        (new RacikanPosMasterSeeder)->run();
        Item::updateOrCreate(['id_item' => 'ITM002'], ['nama_item' => 'Spuit 3 mL', 'tipe_item' => 'lainnya',
            'satuan' => 'pcs', 'harga_default' => 3000, 'stok' => 100, 'kode_akun_pendapatan' => '411', 'is_active' => true]);
        Setting::set('doctor_fee_percent', '60');
    }

    public function test_normalization_is_exact_idempotent_and_changes_only_four_master_accounts(): void
    {
        DB::table('items')->whereIn('id_item', array_keys(LaboratoryRevenueService::ITEMS))->update(['kode_akun_pendapatan' => '412']);
        foreach (['OTHER-SPUIT' => ['Spuit 3 mL', 'lainnya', '411'], 'OTHER-LAB' => ['LAB: CEK GULA DARAH', 'jasa', '412']] as $id => [$name, $type, $account]) {
            Item::create(['id_item' => $id, 'nama_item' => $name, 'tipe_item' => $type, 'kode_akun_pendapatan' => $account]);
        }
        $before = $this->snapshot();
        $this->upgrade();
        $expected = $before;
        foreach ($expected['items'] as &$row) {
            if ($row['id_item'] === 'ITM002') {
                $row['kode_akun_pendapatan'] = '417';
            }
            if (isset(LaboratoryRevenueService::ITEMS[$row['id_item']])) {
                $row['kode_akun_pendapatan'] = '413';
            }
        }
        unset($row);
        $this->assertSame($expected, $this->snapshot());
        $this->upgrade();
        $this->migration()->down();
        $this->assertSame($expected, $this->snapshot());
    }

    #[DataProvider('conflictingIdentities')]
    public function test_normalization_preserves_reused_names_types_and_custom_accounts(string $id, array $changes): void
    {
        DB::table('items')->whereIn('id_item', array_keys(LaboratoryRevenueService::ITEMS))->update(['kode_akun_pendapatan' => '412']);
        Item::whereKey($id)->update($changes);
        $before = Item::findOrFail($id)->getRawOriginal();
        $this->upgrade();
        $this->assertSame($before, Item::findOrFail($id)->getRawOriginal());
    }

    public static function conflictingIdentities(): array
    {
        return [
            ['ITM002', ['nama_item' => 'Spuit 5 mL']], ['ITM002', ['nama_item' => 'spuit 3 ml']],
            ['ITM002', ['tipe_item' => 'obat']], ['ITM002', ['kode_akun_pendapatan' => '416']],
            ['JSA005', ['nama_item' => 'Different laboratory']], ['JSA006', ['tipe_item' => 'lainnya']],
            ['JSA007', ['kode_akun_pendapatan' => '418']],
        ];
    }

    #[DataProvider('invalidDestination')]
    public function test_invalid_destination_aborts_without_partial_master_correction(string $code, string $field, string $value): void
    {
        DB::table('items')->whereIn('id_item', array_keys(LaboratoryRevenueService::ITEMS))->update(['kode_akun_pendapatan' => '412']);
        Coa::whereKey($code)->update([$field => $value]);
        $before = $this->snapshot();
        try {
            $this->upgrade();
            $this->fail('Invalid destination must abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($code, $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidDestination(): array
    {
        return [['413', 'nama_akun', 'Other account'], ['417', 'status', 'nonaktif'], ['413', 'tipe', 'beban']];
    }

    public function test_fresh_seed_reseed_and_admin_edits_preserve_approved_and_custom_classification(): void
    {
        foreach (['JSA001' => '412', 'JSA002' => '418', 'JSA003' => '418', 'JSA004' => '418',
            'JSA005' => '413', 'JSA006' => '413', 'JSA007' => '413', 'JSA008' => '412', 'JSA009' => '412',
            'JSA010' => '415', 'ITM005' => '416', 'OBT001' => '411'] as $id => $code) {
            $this->assertSame($code, Item::findOrFail($id)->kode_akun_pendapatan);
        }
        Item::findOrFail('JSA005')->update(['kode_akun_pendapatan' => '418']);
        Item::findOrFail('JSA006')->update(['kode_akun_pendapatan' => '412']);
        Item::findOrFail('JSA007')->update(['nama_item' => 'Custom reused identity', 'kode_akun_pendapatan' => '412']);
        Item::findOrFail('JSA008')->update(['kode_akun_pendapatan' => '418']);
        (new ItemSeeder)->run();
        (new ItemSeeder)->run();
        foreach (['JSA005' => '418', 'JSA006' => '413', 'JSA007' => '412', 'JSA008' => '418', 'JSA009' => '412'] as $id => $code) {
            $this->assertSame($code, Item::findOrFail($id)->kode_akun_pendapatan);
        }
        $this->assertSame('Custom reused identity', Item::findOrFail('JSA007')->nama_item);
        $this->upgrade();
        (new ItemSeeder)->run();
        $spuit = Item::findOrFail('ITM002');
        app(ItemService::class)->update($spuit, ['nama_item' => $spuit->nama_item, 'tipe_item' => 'lainnya', 'harga_default' => 3100], true);
        $this->assertSame('417', $spuit->fresh()->kode_akun_pendapatan);
        foreach (['lainnya' => '417', 'jasa' => '412', 'obat' => '411'] as $type => $account) {
            $item = app(ItemService::class)->create(['nama_item' => 'Generic '.$type, 'tipe_item' => $type, 'harga_default' => 1000], true, true);
            $this->assertSame($account, $item->kode_akun_pendapatan);
        }
    }

    #[DataProvider('laboratoryIds')]
    public function test_legacy_lab_rme_snapshot_imports_and_reconciles_editable_pos_without_modifying_source(string $id): void
    {
        $rme = $this->rme();
        $item = Item::findOrFail($id);
        $source = $rme->layanan()->create(['id_item' => $id, 'jenis_layanan' => 'lab', 'nama_layanan' => $item->nama_item,
            'qty' => 1, 'tarif' => 20000, 'kode_akun_pendapatan_snapshot' => '412']);
        $before = $source->fresh()->getRawOriginal();
        $trx = $this->transaction('NEW-LAB', $rme);
        $this->sync($trx, $rme);
        $detail = $trx->detailTransaksis()->where('rme_layanan_id', $source->id)->sole();
        $this->assertSame('413', $detail->kode_akun_pendapatan);
        $detail->update(['kode_akun_pendapatan' => '412']);
        $this->sync($trx->fresh(), $rme->fresh());
        $this->assertSame('413', $detail->fresh()->kode_akun_pendapatan);
        $this->assertSame($before, $source->fresh()->getRawOriginal());
        $source->update(['kode_akun_pendapatan_snapshot' => '418']);
        $this->sync($trx->fresh(), $rme->fresh());
        $this->assertSame('418', $detail->fresh()->kode_akun_pendapatan);
        DB::table('transaksi_penjualans')->where('id_transaksi', $trx->id_transaksi)->update(['finalized_at' => now()]);
        $beforeDetail = $detail->fresh()->getRawOriginal();
        try {
            $this->sync($trx->fresh(), $rme->fresh());
            $this->fail('Finalized cart must stay locked.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('difinalisasi', $exception->getMessage());
        }
        $this->assertSame($beforeDetail, $detail->fresh()->getRawOriginal());
    }

    public static function laboratoryIds(): array
    {
        return [['JSA005'], ['JSA006'], ['JSA007']];
    }

    public function test_resolver_never_guesses_lab_by_name_or_overrides_custom_source_or_uncorrected_master(): void
    {
        $resolver = app(LaboratoryRevenueService::class);
        $lab = Item::findOrFail('JSA005');
        $this->assertSame('418', $resolver->accountForNewDetail($lab, '418'));
        $this->assertSame('413', $resolver->accountForNewDetail($lab, null));
        $lab->kode_akun_pendapatan = '412';
        $this->assertSame('412', $resolver->accountForNewDetail($lab, '412'));
        $lab->kode_akun_pendapatan = '413';
        $lab->nama_item = 'Custom service';
        $this->assertSame('412', $resolver->accountForNewDetail($lab, '412'));
        $lab->nama_item = LaboratoryRevenueService::ITEMS['JSA005'];
        $lab->tipe_item = 'lainnya';
        $this->assertSame('412', $resolver->accountForNewDetail($lab, '412'));
        $other = new Item(['id_item' => 'OTHER-LAB', 'nama_item' => LaboratoryRevenueService::ITEMS['JSA005'], 'tipe_item' => 'jasa', 'kode_akun_pendapatan' => '413']);
        $this->assertSame('412', $resolver->accountForNewDetail($other, '412'));
    }

    public function test_new_material_import_and_payment_use_417_while_medicine_uses_411(): void
    {
        $this->upgrade();
        $unit = \App\Models\Satuan::firstOrCreate(['kode' => 'pcs'], ['nama' => 'Pcs']);
        Item::findOrFail('ITM002')->itemUnits()->create(['satuan_id' => $unit->id, 'factor_to_base' => 1, 'is_default' => true]);
        $rme = $this->rme();
        $service = $rme->layanan()->create(['id_item' => 'JSA002', 'jenis_layanan' => 'tindakan', 'nama_layanan' => 'TINDAKAN: NEBULIZER', 'qty' => 1, 'tarif' => 35000, 'kode_akun_pendapatan_snapshot' => '418']);
        $service->materials()->create(['id_item' => 'ITM002', 'nama_item_snapshot' => 'Spuit 3 mL', 'satuan_snapshot' => 'pcs', 'qty' => 1]);
        $trx = $this->transaction('NEW-MATERIAL', $rme);
        $this->sync($trx, $rme);
        app(RmeMaterialImportService::class)->import($trx, $rme->id_rme);
        $this->assertSame('417', $trx->detailTransaksis()->where('id_item', 'ITM002')->sole()->kode_akun_pendapatan);
        $this->addDetail($trx, 'OBT001', 5000);
        $entries = $this->postJournal($trx);
        $this->assertSame(3000, $entries->where('kode_akun', '417')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(5000, $entries->where('kode_akun', '411')->where('posisi_dr_cr', 'K')->sum('nominal'));
    }

    #[DataProvider('paymentCases')]
    public function test_mixed_cash_qris_discount_journals_keep_lab_and_other_revenue_separate_and_balance(string $method, int $discount): void
    {
        $this->upgrade();
        $trx = $this->transaction('MIXED', $this->rme());
        $trx->update(['diskon' => $discount]);
        foreach (['JSA001' => 200000, 'JSA005' => 20000, 'JSA006' => 30000, 'JSA007' => 30000,
            'JSA002' => 35000, 'ITM002' => 3000, 'OBT001' => 5000, 'JSA010' => 10000, 'ITM005' => 5000] as $id => $amount) {
            $this->addDetail($trx, $id, $amount);
        }
        $entries = $this->postJournal($trx->fresh(), $method);
        foreach (['411' => 5000, '413' => 80000, '418' => 35000, '417' => 3000, '415' => 10000, '416' => 5000] as $code => $amount) {
            $this->assertSame($amount, $entries->where('posisi_dr_cr', 'K')->where('kode_akun', $code)->sum('nominal'));
        }
        $doctor = $discount === 0 ? 120000 : 108000;
        $this->assertSame($doctor, $entries->where('kode_akun', '212')->sum('nominal'));
        $this->assertSame($discount === 0 ? 80000 : 72000, $entries->where('kode_akun', '412')->sum('nominal'));
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame($discount === 0 ? 0 : 13800, $entries->where('kode_akun', '414')->sum('nominal'));
        $this->assertSame($method === 'cash' ? 1 : 0, $entries->where('kode_akun', '111')->count());
        $this->assertSame($method === 'qris' ? 1 : 0, $entries->where('kode_akun', '113')->count());
        $before = $entries->toJson();
        $this->assertSame($before, $this->postJournal($trx->fresh(), $method)->toJson());
    }

    public static function paymentCases(): array
    {
        return [['cash', 0], ['cash', 10], ['qris', 0], ['qris', 10]];
    }

    public function test_lab_only_creates_no_doctor_liability(): void
    {
        $trx = $this->transaction('LAB-ONLY', $this->rme());
        foreach (array_keys(LaboratoryRevenueService::ITEMS) as $id) {
            $this->addDetail($trx, $id, 20000);
        }
        $entries = $this->postJournal($trx);
        $this->assertSame(60000, $entries->where('kode_akun', '413')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '212')->count());
        $this->assertSame(0, $entries->where('kode_akun', '412')->count());
    }

    public function test_migration_reseed_and_reposting_preserve_historical_trx_000011_lab_details_journals_and_rme_sources(): void
    {
        DB::table('items')->whereIn('id_item', array_keys(LaboratoryRevenueService::ITEMS))->update(['kode_akun_pendapatan' => '412']);
        $rme = $this->rme();
        $rme->layanan()->create(['id_item' => 'JSA005', 'jenis_layanan' => 'lab', 'nama_layanan' => LaboratoryRevenueService::ITEMS['JSA005'], 'qty' => 1, 'tarif' => 20000, 'kode_akun_pendapatan_snapshot' => '412']);
        foreach (['TRX-000011', 'HIST-LAB'] as $id) {
            $trx = $this->transaction($id, $rme);
            $this->addDetail($trx, 'ITM002', 3000);
            $this->addDetail($trx, 'JSA005', 20000);
            $this->postJournal($trx);
            DB::table('transaksi_penjualans')->where('id_transaksi', $id)->update(['finalized_at' => now(), 'status_pembayaran' => 'paid']);
        }
        $before = $this->history();
        $this->upgrade();
        (new ItemSeeder)->run();
        $this->upgrade();
        foreach (['TRX-000011', 'HIST-LAB'] as $id) {
            $this->postJournal(TransaksiPenjualan::findOrFail($id));
        }
        $this->assertSame($before, $this->history());
    }

    public function test_mariadb_compiles_the_actual_migration_with_only_guarded_master_updates(): void
    {
        $connection = new class(fn () => throw new RuntimeException('Live connection forbidden'), 'compilation_only', '', ['driver' => 'mysql']) extends \Illuminate\Database\MySqlConnection
        {
            public function isMaria()
            {
                return true;
            }

            public function getServerVersion(): string
            {
                return '10.4.28';
            }

            protected function escapeString($value)
            {
                return "'".str_replace("'", "''", $value)."'";
            }

            public function transaction(\Closure $callback, $attempts = 1)
            {
                return $callback($this);
            }

            public function select($query, $bindings = [], $useReadPdo = true)
            {
                $result = parent::select($query, $bindings, $useReadPdo);
                if (! $this->pretending()) {
                    throw new RuntimeException('Compilation only');
                }
                if (str_contains($query, '`items`')) {
                    $id = $bindings[0];

                    return [(object) ['nama_item' => $id === 'ITM002' ? 'Spuit 3 mL' : LaboratoryRevenueService::ITEMS[$id],
                        'tipe_item' => $id === 'ITM002' ? 'lainnya' : 'jasa',
                        'kode_akun_pendapatan' => $id === 'ITM002' ? '411' : '412']];
                }

                return [(object) ['nama_akun' => $bindings[0] === '417' ? 'Penjualan Bahan/Alat Medis' : 'Pendapatan Jasa Laboratorium',
                    'tipe' => 'pendapatan', 'status' => 'aktif']];
            }
        };
        $original = DB::getFacadeRoot();
        DB::swap($connection);
        try {
            $queries = $connection->pretend(fn () => $this->migration()->up());
        } finally {
            DB::swap($original);
        }
        $updates = collect($queries)->filter(fn ($query) => str_starts_with($query['query'], 'update'));
        $this->assertCount(4, $updates);
        $this->assertSame([['417', 'ITM002', '411'], ['413', 'JSA005', '412'], ['413', 'JSA006', '412'], ['413', 'JSA007', '412']], $updates->pluck('bindings')->values()->all());
        foreach ($updates as $query) {
            [$to, $id, $from] = $query['bindings'];
            $this->assertSame("update `items` set `kode_akun_pendapatan` = '$to' where `id_item` = '$id' and `kode_akun_pendapatan` = '$from'", $query['query']);
        }
        $this->assertCount(8, collect($queries)->filter(fn ($query) => str_contains($query['query'], 'for update')));
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_10_18_020000_classify_canonical_spuit_and_laboratory_revenue.php');
    }

    private function upgrade(): void
    {
        $this->migration()->up();
    }

    private function rme(): Rme
    {
        $user = User::factory()->create(['role' => 'dokter']);
        $doctor = Dokter::create(['id_dokter' => 'DR-CLASS', 'user_id' => $user->id]);
        $patient = Pasien::create(['id_pasien' => 'PAT-CLASS', 'nama_pasien' => 'Patient', 'no_rm' => 'RM-CLASS', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);

        return Rme::create(['id_rme' => 'RME-CLASS', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => Rme::STATUS_FINAL]);
    }

    private function transaction(string $id, Rme $rme): TransaksiPenjualan
    {
        return TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id, 'tgl_transaksi' => today(), 'id_rme' => $rme->id_rme, 'id_pasien' => $rme->id_pasien, 'id_dokter' => $rme->id_dokter, 'status_pembayaran' => 'unpaid']);
    }

    private function sync(TransaksiPenjualan $trx, Rme $rme): void
    {
        (new ReflectionMethod(KasirPosController::class, 'syncRmeCart'))->invoke(app(KasirPosController::class), $trx, $rme);
    }

    private function addDetail(TransaksiPenjualan $trx, string $id, int $amount): void
    {
        $item = Item::findOrFail($id);
        $trx->detailTransaksis()->create(['id_item' => $id, 'nama_item_snapshot' => $item->nama_item, 'qty' => 1, 'harga_satuan' => $amount, 'subtotal' => $amount, 'kode_akun_pendapatan' => $item->kode_akun_pendapatan, 'source' => 'manual']);
    }

    private function postJournal(TransaksiPenjualan $trx, string $method = 'cash')
    {
        $gross = app(TransactionTotalService::class)->calculate($trx)['total'];
        $mdr = $method === 'qris' ? (int) round($gross * 0.007) : 0;
        $payment = Pembayaran::firstOrCreate(['id_pembayaran' => 'PAY-'.$trx->id_transaksi], ['id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => $method, 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => $gross,
            'net_amount' => $gross - $mdr, 'fee_mdr' => $mdr, 'tgl_pembayaran' => now()]);

        if ($payment->wasRecentlyCreated) {
            $payment->forceFill(['mdr_amount' => $mdr])->save();
        }

        return $method === 'cash' ? app(PaymentJournalService::class)->postCustomerPayment($payment) : app(PaymentJournalService::class)->postQrisSettlement($payment);
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (Schema::getTables() as $table) {
            $result[$table['name']] = DB::table($table['name'])->orderByRaw('1')->get()->toJson();
        }
        // Rows need to be editable to describe only the approved master-column deltas.
        $result['items'] = DB::table('items')->orderBy('id_item')->get()->map(fn ($row) => (array) $row)->all();

        return $result;
    }

    private function history(): array
    {
        $result = [];
        foreach (['transaksi_penjualans', 'detail_transaksis', 'jurnal_entries', 'rme_layanans'] as $table) {
            $result[$table] = DB::table($table)->orderByRaw('1')->get()->toJson();
        }

        return $result;
    }
}
