<?php

namespace Tests\Unit;

use App\Http\Controllers\Kasir\LaporanAkuntansiController;
use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\JurnalEntry;
use Illuminate\Support\Collection;
use Tests\TestCase;

class LedgerBalanceTest extends TestCase
{
    public function testDebitNormalRunningBalance(): void
    {
        $controller = new class extends LaporanAkuntansiController {
            public function sumNetPublic($entries, string $normalBalance): int
            {
                return $this->sumNet($entries, $normalBalance);
            }
        };

        $entries = new Collection([
            new JurnalEntry(['posisi_dr_cr' => 'D', 'nominal' => 1000000]),
            new JurnalEntry(['posisi_dr_cr' => 'K', 'nominal' => 200000]),
        ]);

        $this->assertSame(800000, $controller->sumNetPublic($entries, 'D'));
    }

    public function testCreditNormalRunningBalance(): void
    {
        $controller = new class extends LaporanAkuntansiController {
            public function sumNetPublic($entries, string $normalBalance): int
            {
                return $this->sumNet($entries, $normalBalance);
            }
        };

        $entries = new Collection([
            new JurnalEntry(['posisi_dr_cr' => 'K', 'nominal' => 2000000]),
            new JurnalEntry(['posisi_dr_cr' => 'D', 'nominal' => 100000]),
        ]);

        $this->assertSame(1900000, $controller->sumNetPublic($entries, 'K'));
    }

    public function testCoaNormalBalanceFromHeader(): void
    {
        $header = new CoaHeader(['normal_balance' => 'K']);
        $coa = new Coa(['tipe' => 'aset']);
        $coa->setRelation('header', $header);

        $this->assertSame('K', $coa->normalBalance());

        $coa->setRelation('header', null);
        $coa->tipe = 'pendapatan';
        $this->assertSame('K', $coa->normalBalance());
    }
}
