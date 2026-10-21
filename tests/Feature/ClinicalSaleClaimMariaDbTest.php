<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Opt-in on a separately migrated clinical_claim_* database; never application data. */
class ClinicalSaleClaimMariaDbTest extends TestCase
{
    public function test_competing_clinical_claims_are_serialized(): void
    {
        $expected = getenv('CLINICAL_CLAIM_TEST_DATABASE');
        if (DB::connection()->getDriverName() !== 'mysql' || ! $expected
            || ! str_starts_with($expected, 'clinical_claim_') || DB::connection()->getDatabaseName() !== $expected) {
            $this->markTestSkipped('Requires opted-in, separately migrated clinical_claim_* database.');
        }
        $suffix = Str::upper(Str::random(8));
        $doctor = Dokter::create(['id_dokter' => 'D'.$suffix, 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $cashier = Kasir::create(['id_kasir' => 'K'.$suffix, 'user_id' => User::factory()->create(['role' => 'kasir'])->id, 'shift_jaga' => 1]);
        $patient = Pasien::create(['id_pasien' => 'P'.$suffix, 'no_rm' => 'P'.$suffix, 'nama_pasien' => 'Claim race', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $rme = Rme::create(['id_rme' => 'R'.$suffix, 'id_dokter' => $doctor->id_dokter, 'id_pasien' => $patient->id_pasien, 'status_rme' => 'final', 'tgl_kunjungan' => today()]);
        $drafts = [];
        foreach ([0, 1] as $i) {
            $drafts[] = TransaksiPenjualan::create(['id_transaksi' => 'T'.$suffix.$i, 'no_transaksi' => 'T'.$suffix.$i,
                'id_kasir' => $cashier->id_kasir, 'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid', 'total' => 0, 'subtotal' => 0]);
        }

        $dir = sys_get_temp_dir().'/clinical-claim-'.Str::random(12);
        mkdir($dir, 0700);
        $worker = $dir.'/worker.php';
        file_put_contents($worker, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'mysql', 'database.connections.mysql'=>json_decode(base64_decode(getenv('CLAIM_TEST_CONNECTION')), true), 'cache.default'=>'array']);
Illuminate\Support\Facades\DB::purge('mysql');
$db = Illuminate\Support\Facades\DB::connection();
if ($db->getDriverName() !== 'mysql' || ! str_starts_with($db->getDatabaseName(), 'clinical_claim_')) exit(2);
$db->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
file_put_contents($argv[4], 'ready');
try {
    $db->transaction(function () use ($argv) {
        $trx = app(App\Services\ClinicalSaleClaimService::class)->lockTransaction($argv[2], $argv[3]);
        app(App\Services\TransactionIdentityService::class)->inherit($trx, App\Models\Rme::findOrFail($argv[3]));
        $trx->save();
    }, 3);
    echo json_encode('accepted');
} catch (RuntimeException $e) {
    if (! str_contains($e->getMessage(), 'transaksi lain')) throw $e;
    echo json_encode('blocked');
}
WORKER);
        $processes = [];
        DB::beginTransaction();
        try {
            Rme::whereKey($rme->id_rme)->lockForUpdate()->firstOrFail();
            foreach ($drafts as $i => $draft) {
                $process = new Process([PHP_BINARY, $worker, base_path(), $draft->id_transaksi, $rme->id_rme, $dir.'/ready-'.$i],
                    base_path(), ['CLAIM_TEST_CONNECTION' => base64_encode(json_encode(DB::connection()->getConfig()))]);
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((! file_exists($dir.'/ready-0') || ! file_exists($dir.'/ready-1')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            foreach ([0, 1] as $i) {
                $this->assertFileExists($dir.'/ready-'.$i);
                $this->assertTrue($processes[$i]->isRunning());
            }
            DB::commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            sort($results);
            $this->assertSame(['accepted', 'blocked'], $results);
            $this->assertSame(1, TransaksiPenjualan::where('id_rme', $rme->id_rme)->count());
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
