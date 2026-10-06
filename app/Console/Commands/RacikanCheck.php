<?php

namespace App\Console\Commands;

use App\Services\RacikanReadinessService;
use App\Services\Kasir\RacikanPosComponentService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

class RacikanCheck extends Command
{
    protected $signature = 'racikan:check {--packaging='.RacikanPosComponentService::PACKAGING_ITEM_ID.' : Item kemasan yang digunakan} {--without-packaging : Periksa kesiapan racikan tanpa kemasan tambahan}';

    protected $description = 'Periksa schema dan konfigurasi racikan secara read-only';

    public function handle(RacikanReadinessService $service): int
    {
        try {
            $checks = $service->inspect($this->option('without-packaging') ? null : $this->option('packaging'));
        } catch (QueryException $exception) {
            $this->error('FAIL: Database tidak dapat diperiksa. Periksa koneksi dan migrasi.');

            return self::FAILURE;
        }
        $this->table(['Check', 'Status', 'Detail'], array_map(fn ($c) => array_values($c), $checks));

        return collect($checks)->contains('status', 'FAIL') ? self::FAILURE : self::SUCCESS;
    }
}
