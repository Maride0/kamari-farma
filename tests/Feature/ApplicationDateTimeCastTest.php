<?php

namespace Tests\Feature;

use App\Casts\ApplicationDateTime;
use App\Models\Rme;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTime;
use DateTimeImmutable;
use Tests\TestCase;

class ApplicationDateTimeCastTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-09-13T19:34:56Z'));
    }

    public function test_equivalent_instants_and_local_wall_time_have_identical_storage(): void
    {
        $cast = new ApplicationDateTime;
        $rme = new Rme;
        $inputs = [
            'immutable Carbon' => CarbonImmutable::now('UTC'),
            'mutable Carbon' => Carbon::now('UTC'),
            'immutable DateTime' => new DateTimeImmutable('2026-09-13T19:34:56Z'),
            'mutable DateTime' => new DateTime('2026-09-13T19:34:56Z'),
            'UTC string' => '2026-09-13T19:34:56Z',
            'positive offset' => '2026-09-14T00:34:56+05:00',
            'negative offset' => '2026-09-13T15:34:56-04:00',
            'local wall time' => '2026-09-14 02:34:56',
        ];

        foreach ($inputs as $label => $input) {
            $this->assertSame('2026-09-14 02:34:56', $cast->set($rme, 'registered_at', $input, []), $label);
        }
        $this->assertSame('2026-09-13 19:34:56 +00:00', $inputs['mutable Carbon']->format('Y-m-d H:i:s P'));
        $this->assertSame('2026-09-13 19:34:56 +00:00', $inputs['mutable DateTime']->format('Y-m-d H:i:s P'));
    }

    public function test_local_storage_reads_in_application_timezone_and_round_trips_without_double_conversion(): void
    {
        $cast = new ApplicationDateTime;
        $rme = new Rme;
        $stored = '2026-09-14 02:34:56';
        $read = $cast->get($rme, 'registered_at', $stored, []);

        $this->assertSame('Asia/Jakarta', $read->timezoneName);
        $this->assertSame($stored, $read->format('Y-m-d H:i:s'));
        $this->assertTrue($read->equalTo(CarbonImmutable::now('UTC')));
        $this->assertSame($stored, $cast->set($rme, 'registered_at', $read, []));
    }

    public function test_null_remains_null_on_read_and_write(): void
    {
        $cast = new ApplicationDateTime;
        $rme = new Rme;

        $this->assertNull($cast->set($rme, 'registered_at', null, []));
        $this->assertNull($cast->get($rme, 'registered_at', null, []));
    }

    public function test_normalization_uses_configured_timezone(): void
    {
        config(['app.timezone' => 'UTC']);
        $cast = new ApplicationDateTime;
        $rme = new Rme;

        $this->assertSame('2026-09-13 19:34:56', $cast->set($rme, 'registered_at', '2026-09-14T02:34:56+07:00', []));
        $this->assertSame('2026-09-13 19:34:56', $cast->set($rme, 'registered_at', '2026-09-13 19:34:56', []));
    }
}
