<?php

namespace Tests\Unit;

use App\Http\Controllers\Kasir\LaporanAkuntansiController;
use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\JurnalEntry;
use App\Http\Controllers\Admin\LaporanAkuntansiController as AdminLaporanAkuntansiController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Tests\TestCase;

class LedgerBalanceTest extends TestCase
{
    use RefreshDatabase;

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

    public function testAdminLedgerContinuesDebitBalanceAcrossPagesAndFiltersRows(): void
    {
        Coa::create(['kode_akun' => '111', 'nama_akun' => 'Kas', 'tipe' => 'aset']);
        Coa::create(['kode_akun' => '411', 'nama_akun' => 'Penjualan', 'tipe' => 'pendapatan']);

        foreach (range(1, 51) as $index) {
            JurnalEntry::create([
                'tgl_jurnal' => '2026-10-01',
                'ref_type' => 'payment',
                'ref_id' => 'PAY-'.$index,
                'kode_akun' => '111',
                'posisi_dr_cr' => 'D',
                'nominal' => 100,
            ]);
        }
        JurnalEntry::create([
            'tgl_jurnal' => '2026-09-30',
            'ref_type' => 'payment',
            'ref_id' => 'OUTSIDE',
            'kode_akun' => '111',
            'posisi_dr_cr' => 'D',
            'nominal' => 900,
        ]);
        JurnalEntry::create([
            'tgl_jurnal' => '2026-10-01',
            'ref_type' => 'payment',
            'ref_id' => 'OTHER-ACCOUNT',
            'kode_akun' => '411',
            'posisi_dr_cr' => 'K',
            'nominal' => 700,
        ]);

        Paginator::currentPageResolver(fn () => 2);
        $view = app(AdminLaporanAkuntansiController::class)->bukuBesar(Request::create(
            '/admin/laporan/buku-besar',
            'GET',
            ['kode_akun' => '111', 'from' => '2026-10-01', 'to' => '2026-10-31', 'page' => 2]
        ));
        $data = $view->getData();
        $first = $data['entries']->first();

        $this->assertSame('PAY-51', $first->ref_id);
        $this->assertSame(5100, $data['runningBalances'][$first->id]);
    }

    public function testAdminLedgerContinuesCreditNormalBalanceAcrossPages(): void
    {
        Coa::create(['kode_akun' => '411', 'nama_akun' => 'Pendapatan', 'tipe' => 'pendapatan']);

        foreach (range(1, 51) as $index) {
            JurnalEntry::create([
                'tgl_jurnal' => '2026-10-01',
                'ref_type' => 'payment',
                'ref_id' => 'REV-'.$index,
                'kode_akun' => '411',
                'posisi_dr_cr' => 'K',
                'nominal' => 100,
            ]);
        }

        Paginator::currentPageResolver(fn () => 2);
        $view = app(AdminLaporanAkuntansiController::class)->bukuBesar(Request::create(
            '/admin/laporan/buku-besar',
            'GET',
            ['kode_akun' => '411', 'from' => '2026-10-01', 'to' => '2026-10-31', 'page' => 2]
        ));
        $data = $view->getData();
        $first = $data['entries']->first();

        $this->assertSame('REV-51', $first->ref_id);
        $this->assertSame(5100, $data['runningBalances'][$first->id]);
    }

    public function testCashierLedgerOpeningBalanceKeepsActiveSearchFilter(): void
    {
        Coa::create(['kode_akun' => '111', 'nama_akun' => 'Kas', 'tipe' => 'aset']);

        foreach (range(1, 51) as $index) {
            JurnalEntry::create([
                'tgl_jurnal' => '2026-10-01',
                'ref_type' => 'payment',
                'ref_id' => 'MATCH-'.$index,
                'kode_akun' => '111',
                'posisi_dr_cr' => 'D',
                'nominal' => 100,
            ]);
        }
        JurnalEntry::create([
            'tgl_jurnal' => '2026-09-30',
            'ref_type' => 'payment',
            'ref_id' => 'OTHER-ACCOUNTING-ROW',
            'kode_akun' => '111',
            'posisi_dr_cr' => 'D',
            'nominal' => 900,
        ]);

        Paginator::currentPageResolver(fn () => 2);
        $view = app(LaporanAkuntansiController::class)->bukuBesar(Request::create(
            '/kasir/laporan/buku-besar',
            'GET',
            ['kode_akun' => '111', 'from' => '2026-10-01', 'to' => '2026-10-31', 'q' => 'MATCH', 'page' => 2]
        ));
        $data = $view->getData();
        $first = $data['entries']->first();

        $this->assertSame('MATCH-51', $first->ref_id);
        $this->assertSame(5100, $data['runningBalances'][$first->id]);
    }
}
