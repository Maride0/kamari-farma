<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Opt-in only: use a separately migrated queue_safety_* database, never application data. */
class QueueSafetyMariaDbTest extends TestCase
{
    public function test_competing_calls_and_called_claims_are_serialized_doctor_wide(): void
    {
        $expected = getenv('QUEUE_MYSQL_TEST_DATABASE');
        if (DB::connection()->getDriverName() !== 'mysql' || ! $expected
            || ! str_starts_with($expected, 'queue_safety_') || DB::connection()->getDatabaseName() !== $expected) {
            $this->markTestSkipped('Requires opted-in, separately migrated queue_safety_* MySQL/MariaDB database.');
        }
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 09:30', 'Asia/Jakarta'));
        $suffix = Str::upper(Str::random(8));
        $doctor = Dokter::create(['id_dokter' => 'DR-'.$suffix, 'user_id' => User::factory()->create(['role' => 'dokter'])->id]);
        $rows = [];
        foreach ([['09:00', '12:00'], ['14:00', '17:00']] as $index => [$start, $end]) {
            $schedule = app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => $start, 'end_time' => $end]);
            $patient = Pasien::create(['id_pasien' => 'P'.$suffix.$index, 'no_rm' => 'RM'.$suffix.$index, 'nama_pasien' => 'Race fixture', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
            $row = app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, '2026-10-20');
            $row->update(['attendance_status' => VisitRegistration::ATTENDANCE_ARRIVED]);
            $rme = Rme::create(['id_rme' => 'R'.$suffix.$index, 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => '2026-10-20', 'status_rme' => Rme::STATUS_DRAFT]);
            app(VisitRegistrationRecordService::class)->linkRme($row, $rme);
            $rows[] = $row->refresh();
        }
        $this->assertSame(['accepted', 'blocked'], $this->race($doctor, $rows, 'call'));
        $this->assertSame(1, $doctor->visitRegistrations()->where('queue_status', VisitRegistration::QUEUE_CALLED)->count());
        // Simulate two previously called sessions to exercise the one-examination lock.
        VisitRegistration::whereIn('id_registrasi', array_map(fn ($row) => $row->id_registrasi, $rows))->update(['queue_status' => VisitRegistration::QUEUE_CALLED]);
        $this->assertSame(['accepted', 'blocked'], $this->race($doctor, $rows, 'claim'));
        $this->assertSame(1, $doctor->visitRegistrations()->where('queue_status', VisitRegistration::QUEUE_IN_SERVICE)->count());
        $this->assertSame(1, Rme::where('id_dokter', $doctor->id_dokter)->where('status_rme', Rme::STATUS_CLAIMED)->count());
    }

    private function race(Dokter $doctor, array $rows, string $action): array
    {
        $dir = sys_get_temp_dir().'/queue-safety-'.Str::random(12);
        mkdir($dir, 0700);
        $worker = $dir.'/worker.php';
        file_put_contents($worker, <<<'WORKER'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'mysql', 'database.connections.mysql' => json_decode(base64_decode(getenv('QUEUE_TEST_CONNECTION')), true), 'cache.default' => 'array']);
Illuminate\Support\Facades\DB::purge('mysql');
$connection = Illuminate\Support\Facades\DB::connection();
if ($connection->getDriverName() !== 'mysql' || ! str_starts_with($connection->getDatabaseName(), 'queue_safety_')) { exit(2); }
$connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$row = App\Models\VisitRegistration::findOrFail($argv[2]);
file_put_contents($argv[4], 'ready');
try {
    if ($argv[3] === 'call') {
        app(App\Services\VisitRegistrationQueueService::class)->call($row);
    } else {
        app(App\Services\RmeService::class)->claim($row->rme, $row->dokter);
    }
    echo json_encode('accepted');
} catch (Illuminate\Validation\ValidationException $e) {
    if (! str_contains($e->getMessage(), 'Dokter masih')) { throw $e; }
    echo json_encode('blocked');
} catch (RuntimeException $e) {
    if (! str_contains($e->getMessage(), 'Dokter masih')) { throw $e; }
    echo json_encode('blocked');
}
WORKER);
        $processes = [];
        DB::beginTransaction();
        try {
            Dokter::whereKey($doctor->id_dokter)->lockForUpdate()->firstOrFail();
            foreach ($rows as $index => $row) {
                $process = new Process([PHP_BINARY, $worker, base_path(), $row->id_registrasi, $action, $dir.'/ready-'.$index], base_path(), ['QUEUE_TEST_CONNECTION' => base64_encode(json_encode(DB::connection()->getConfig()))]);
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
            sort($results);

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
