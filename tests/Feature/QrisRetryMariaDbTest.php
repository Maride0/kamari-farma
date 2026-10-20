<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\Item;
use App\Models\JurnalEntry;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Opt-in, separately migrated qris_retry_* database only. Never uses the application database. */
class QrisRetryMariaDbTest extends TestCase
{
    public function test_overlapping_terminal_retries_and_competing_successes_are_serialized(): void
    {
        $expected = getenv('QRIS_MYSQL_TEST_DATABASE');
        if (DB::connection()->getDriverName() !== 'mysql' || ! $expected
            || ! str_starts_with($expected, 'qris_retry_') || DB::connection()->getDatabaseName() !== $expected) {
            $this->markTestSkipped('Requires opted-in separately migrated qris_retry_* MySQL/MariaDB database.');
        }
        (new CoaSeeder)->run();
        $suffix = Str::upper(Str::random(6));
        $doctor = Dokter::create(['id_dokter' => 'DR-'.$suffix, 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $patient = Pasien::create(['id_pasien' => 'PS-'.$suffix, 'nama_pasien' => 'Concurrency patient', 'no_rm' => 'RM-'.$suffix, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $rme = Rme::create(['id_rme' => 'RM-'.$suffix, 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
        Item::firstOrCreate(['id_item' => 'JSA001'], ['nama_item' => 'KONSULTASI DOKTER', 'tipe_item' => 'jasa', 'kode_akun_pendapatan' => '412']);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-'.$suffix, 'no_transaksi' => 'TRX-'.$suffix, 'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter, 'id_rme' => $rme->id_rme, 'tgl_transaksi' => today(), 'subtotal' => 2000, 'total' => 2000,
            'status_pembayaran' => 'unpaid', 'finalized_at' => now()]);
        DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'JSA001', 'nama_item_snapshot' => 'KONSULTASI DOKTER',
            'qty' => 1, 'harga_satuan' => 2000, 'subtotal' => 2000, 'kode_akun_pendapatan' => '412', 'source' => 'manual']);
        $old = Pembayaran::create(['id_pembayaran' => 'OLD-'.$suffix, 'id_transaksi' => $trx->id_transaksi, 'metode_pembayaran' => 'qris',
            'status_pembayaran' => 'expired', 'gross_amount' => 2000, 'order_id' => 'ORDER-'.$suffix]);
        $before = $old->fresh()->toJson();
        $results = $this->race($trx, 'create', ['', '']);
        $this->assertSame($results[0]['payment_id'], $results[1]['payment_id']);
        $this->assertSame(2, $trx->pembayarans()->count());
        $this->assertSame($before, $old->fresh()->toJson());
        $this->assertSame(0, JurnalEntry::where('ref_type', 'payment')->whereIn('ref_id', $trx->pembayarans()->pluck('id_pembayaran'))->count());
        $new = $trx->pembayarans()->whereKeyNot($old->id_pembayaran)->sole();
        $this->assertNotSame($old->order_id, $new->order_id);
        $results = $this->race($trx, 'success', [$old->order_id, $new->order_id]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame(['conflict', 'paid'], $statuses);
        $this->assertSame('paid', $trx->fresh()->status_pembayaran);
        $paid = $trx->pembayarans()->where('status_pembayaran', 'paid_by_customer')->sole();
        $entries = JurnalEntry::where('ref_type', 'payment')->whereIn('ref_id', $trx->pembayarans()->pluck('id_pembayaran'))->get();
        $this->assertSame([$paid->id_pembayaran], $entries->pluck('ref_id')->unique()->values()->all());
        $this->assertSame(1, $entries->where('kode_akun', '212')->count());
        $this->assertSame(1200, $entries->where('kode_akun', '212')->sum('nominal'));
        $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $beforeEntries = $entries->toJson();
        $beforePayment = $paid->fresh()->toJson();
        $repeats = $this->race($trx, 'success', [$paid->order_id, $paid->order_id]);
        $this->assertSame(['paid', 'paid'], array_column($repeats, 'status'));
        $this->assertSame($beforeEntries, JurnalEntry::where('ref_type', 'payment')->whereIn('ref_id', $trx->pembayarans()->pluck('id_pembayaran'))->get()->toJson());
        $this->assertSame($beforePayment, $paid->fresh()->toJson());
    }

    public function test_cash_replays_and_cash_competing_with_late_qris_success_are_serialized(): void
    {
        $expected = getenv('QRIS_MYSQL_TEST_DATABASE');
        if (DB::connection()->getDriverName() !== 'mysql' || ! $expected
            || ! str_starts_with($expected, 'qris_retry_') || DB::connection()->getDatabaseName() !== $expected) {
            $this->markTestSkipped('Requires opted-in separately migrated qris_retry_* MySQL/MariaDB database.');
        }
        (new CoaSeeder)->run();
        foreach (['cash', 'cash_or_success'] as $mode) {
            $suffix = Str::upper(Str::random(6));
            $doctor = Dokter::create(['id_dokter' => 'DR-'.$suffix, 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
            $patient = Pasien::create(['id_pasien' => 'PS-'.$suffix, 'nama_pasien' => 'Cash race', 'no_rm' => 'RM-'.$suffix, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
            $rme = Rme::create(['id_rme' => 'RM-'.$suffix, 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
            Item::firstOrCreate(['id_item' => 'JSA001'], ['nama_item' => 'KONSULTASI DOKTER', 'tipe_item' => 'jasa', 'kode_akun_pendapatan' => '412']);
            $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-'.$suffix, 'no_transaksi' => 'TRX-'.$suffix, 'id_pasien' => $patient->id_pasien,
                'id_dokter' => $doctor->id_dokter, 'id_rme' => $rme->id_rme, 'tgl_transaksi' => today(), 'subtotal' => 2000, 'total' => 2000,
                'status_pembayaran' => 'unpaid', 'finalized_at' => now()]);
            DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'JSA001', 'nama_item_snapshot' => 'KONSULTASI DOKTER',
                'qty' => 1, 'harga_satuan' => 2000, 'subtotal' => 2000, 'kode_akun_pendapatan' => '412', 'source' => 'manual']);
            $old = Pembayaran::create(['id_pembayaran' => 'OLD-'.$suffix, 'id_transaksi' => $trx->id_transaksi, 'metode_pembayaran' => 'qris',
                'status_pembayaran' => 'expired', 'gross_amount' => 2000, 'order_id' => 'ORDER-'.$suffix]);
            $results = $this->race($trx, $mode, ['cash', $old->order_id]);
            if ($mode === 'cash') {
                $this->assertSame($results[0]['payment_id'], $results[1]['payment_id']);
            } else {
                $statuses = array_column($results, 'status');
                sort($statuses);
                $this->assertSame(['conflict', 'paid'], $statuses);
            }
            $this->assertSame('ORDER-'.$suffix, $old->fresh()->order_id);
            $this->assertSame('qris', $old->fresh()->metode_pembayaran);
            $this->assertSame(1, $trx->pembayarans()->whereIn('status_pembayaran', ['paid_by_customer', 'settled_to_bank'])->count());
            $entries = JurnalEntry::where('ref_type', 'payment')->whereIn('ref_id', $trx->pembayarans()->pluck('id_pembayaran'))->get();
            $this->assertSame(1, $entries->pluck('ref_id')->unique()->count());
            $this->assertSame(1, $entries->where('kode_akun', '212')->count());
            $this->assertSame(2000, (int) $entries->where('posisi_dr_cr', 'D')->sum('nominal'));
            $this->assertSame(2000, (int) $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        }
    }

    private function race(TransaksiPenjualan $trx, string $mode, array $orders): array
    {
        $dir = sys_get_temp_dir().'/qris-race-'.Str::random(12);
        mkdir($dir, 0700);
        $worker = $dir.'/worker.php';
        file_put_contents($worker, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'mysql', 'database.connections.mysql' => json_decode(base64_decode(getenv('QRIS_TEST_CONNECTION')), true),
    'cache.default' => 'array', 'midtrans.server_key' => 'test-key', 'midtrans.fake' => false]);
Illuminate\Support\Facades\DB::purge('mysql');
Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(function ($request) {
    if (str_ends_with($request->url(), '/status')) {
        usleep(200000);
        return Illuminate\Support\Facades\Http::response(['order_id' => rawurldecode(basename(dirname($request->url()))), 'gross_amount' => '2000', 'transaction_status' => 'expire']);
    }
    return Illuminate\Support\Facades\Http::response(['token' => 'test-token'], 201);
});
file_put_contents($argv[5], 'ready');
try {
    if ($argv[3] === 'create') {
        $p = app(App\Services\PaymentService::class)->payQris($argv[2]);
        echo json_encode(['payment_id' => $p->id_pembayaran]);
    } elseif ($argv[3] === 'cash' || ($argv[3] === 'cash_or_success' && $argv[4] === 'cash')) {
        $p = app(App\Services\PaymentService::class)->payCash($argv[2], 3000);
        echo json_encode(['status' => 'paid', 'payment_id' => $p->id_pembayaran]);
    } else {
        app(App\Services\MidtransWebhookService::class)->handle(['order_id' => $argv[4], 'gross_amount' => '2000', 'transaction_status' => 'settlement']);
        echo json_encode(['status' => 'paid']);
    }
} catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException $e) { echo json_encode(['status' => 'conflict']); }
WORKER);
        $processes = [];
        DB::beginTransaction();
        try {
            TransaksiPenjualan::whereKey($trx->id_transaksi)->lockForUpdate()->firstOrFail();
            foreach ($orders as $index => $order) {
                $process = new Process([PHP_BINARY, $worker, base_path(), $trx->id_transaksi, $mode, $order, $dir.'/ready-'.$index], base_path(),
                    ['QRIS_TEST_CONNECTION' => base64_encode(json_encode(DB::connection()->getConfig()))]);
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((! file_exists($dir.'/ready-0') || ! file_exists($dir.'/ready-1')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            foreach ([0, 1] as $index) {
                $this->assertFileExists($dir.'/ready-'.$index);
                $this->assertTrue($processes[$index]->isRunning());
            }
            DB::commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            foreach (glob($dir.'/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
