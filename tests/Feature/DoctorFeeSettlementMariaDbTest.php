<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DoctorFeeSettlement;
use App\Models\DoctorFeeSettlementDetail;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Opt-in only: migrate a NEW isolated database first, never the application database. */
class DoctorFeeSettlementMariaDbTest extends TestCase
{
    public function test_real_repeatable_read_races_membership_uniqueness_and_restrict_foreign_keys(): void
    {
        $expected = getenv('HONOR_MYSQL_TEST_DATABASE');
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql' || ! $expected
            || ! str_starts_with($expected, 'honor_phase2_') || $connection->getDatabaseName() !== $expected) {
            $this->markTestSkipped('Requires explicitly opted-in, separately migrated honor_phase2_* MySQL/MariaDB database.');
        }
        foreach (['111' => 'Kas', '112' => 'Bank', '212' => 'Utang Jasa Dokter'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => $code], ['nama_akun' => $name]);
        }
        $doctor = Dokter::create(['id_dokter' => 'MC-'.Str::random(10),
            'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $first = $this->entitlement($doctor, 120000);
        $this->race($doctor, 120000);
        $settlement = DoctorFeeSettlement::where('doctor_id', $doctor->id_dokter)->sole();
        $original = $settlement->load('details')->toJson();
        $late = $this->entitlement($doctor, 60000);
        $this->race($doctor, 60000);
        $this->assertSame(2, DoctorFeeSettlement::where('doctor_id', $doctor->id_dokter)->count());
        $this->assertSame($original, $settlement->fresh('details')->toJson());
        $details = DoctorFeeSettlementDetail::whereIn('entitlement_journal_entry_id', [$first->id, $late->id])->get();
        $this->assertCount(2, $details);
        $this->assertSame(2, $details->pluck('settlement_id')->unique()->count());
        $this->assertSame(180000, $details->sum('entitlement_amount'));
        $this->assertSame(4, JurnalEntry::whereIn('doctor_fee_settlement_id', $details->pluck('settlement_id'))->count());

        $duplicate = $details->first()->getAttributes();
        unset($duplicate['id']);
        $duplicate['settlement_id'] = $details->last()->settlement_id;
        try {
            DB::table('doctor_fee_settlement_details')->insert($duplicate);
            $this->fail('MariaDB accepted duplicate entitlement membership.');
        } catch (QueryException $exception) {
            $this->assertSame(1062, $exception->errorInfo[1]);
        }
        try {
            DB::table('jurnal_entries')->where('id', $first->id)->delete();
            $this->fail('MariaDB deleted a referenced entitlement.');
        } catch (QueryException $exception) {
            $this->assertSame(1451, $exception->errorInfo[1]);
        }
    }

    private function race(Dokter $doctor, int $expectedAmount): void
    {
        $directory = sys_get_temp_dir().'/honor-race-'.Str::random(12);
        mkdir($directory, 0700);
        $worker = $directory.'/worker.php';
        file_put_contents($worker, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'mysql', 'database.connections.mysql' => json_decode(base64_decode(getenv('HONOR_TEST_CONNECTION')), true), 'cache.default' => 'array']);
Illuminate\Support\Facades\DB::purge('mysql');
Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
file_put_contents($argv[3], 'ready');
$result = app(App\Services\DoctorFeeSettlementService::class)->settle($argv[2], 2026, 10, 'cash');
echo json_encode($result);
WORKER
        );
        $processes = [];
        DB::beginTransaction();
        try {
            // Hold the stable lock so BOTH workers overlap before releasing it.
            Dokter::whereKey($doctor->id_dokter)->lockForUpdate()->firstOrFail();
            foreach ([1, 2] as $index) {
                $process = new Process([PHP_BINARY, $worker, base_path(), $doctor->id_dokter, $directory.'/ready-'.$index],
                    base_path(), ['HONOR_TEST_CONNECTION' => base64_encode(json_encode(DB::connection()->getConfig()))]);
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((! file_exists($directory.'/ready-1') || ! file_exists($directory.'/ready-2')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($directory.'/ready-1');
            $this->assertFileExists($directory.'/ready-2');
            $this->assertTrue($processes[0]->isRunning());
            $this->assertTrue($processes[1]->isRunning());
            DB::commit();
            $amounts = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $amounts[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['amount'];
            }
            sort($amounts);
            $this->assertSame([0, $expectedAmount], $amounts);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private function entitlement(Dokter $doctor, int $amount): JurnalEntry
    {
        $id = Str::random(16);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'MT-'.$id, 'no_transaksi' => 'MT-'.$id,
            'id_dokter' => $doctor->id_dokter, 'tgl_transaksi' => '2026-10-01', 'status_pembayaran' => 'paid']);
        $payment = Pembayaran::create(['id_pembayaran' => 'MP-'.$id, 'id_transaksi' => $trx->id_transaksi,
            'tgl_pembayaran' => '2026-10-02', 'status_pembayaran' => 'paid_by_customer']);

        return JurnalEntry::create(['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran,
            'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => $amount]);
    }
}
