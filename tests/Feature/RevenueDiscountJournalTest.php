<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\JurnalEntry;
use App\Models\TransaksiPenjualan;
use App\Services\GenerateJurnalService;
use Tests\Support\AdminRevenueSchema;
use Tests\TestCase;

class RevenueDiscountJournalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AdminRevenueSchema::create(false);
    }

    public function test_discount_posts_contra_revenue(): void
    {
        Coa::create(['kode_akun' => '111', 'nama_akun' => 'Kas / Bank']);
        Coa::create(['kode_akun' => '411', 'nama_akun' => 'Penjualan Obat']);
        Coa::create(['kode_akun' => '412', 'nama_akun' => 'Pendapatan Jasa Konsultasi']);
        Coa::create(['kode_akun' => '213', 'nama_akun' => 'PPN Keluaran']);
        Coa::create(['kode_akun' => '212', 'nama_akun' => 'Utang Jasa Dokter']);
        Coa::create(['kode_akun' => '511', 'nama_akun' => 'Beban Komisi Dokter']);
        Coa::create(['kode_akun' => '414', 'nama_akun' => 'Potongan Penjualan']);

        $trx = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-TEST-001',
            'no_transaksi' => 'TRX-TEST-001',
            'tgl_transaksi' => now()->toDateString(),
            'subtotal' => 0,
            'diskon' => 10,
            'total' => 0,
            'status_pembayaran' => 'unpaid',
        ]);

        DetailTransaksi::create([
            'id_transaksi' => $trx->id_transaksi,
            'id_item' => null,
            'nama_item_snapshot' => 'Obat A',
            'satuan_snapshot' => 'pcs',
            'qty' => 1,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
            'kode_akun_pendapatan' => '411',
            'source' => 'manual',
        ]);

        app(GenerateJurnalService::class)->postRevenue($trx->refresh());

        $entries = JurnalEntry::where('ref_type', 'revenue')
            ->where('ref_id', $trx->id_transaksi)
            ->get();
        $discount = $entries->firstWhere('kode_akun', '414');

        $this->assertNotNull($discount);
        $this->assertSame('D', $discount->posisi_dr_cr);
        $this->assertSame(10000, (int) $discount->nominal);

        $revenue = $entries->firstWhere('kode_akun', '411');
        $this->assertNotNull($revenue);
        $this->assertSame('K', $revenue->posisi_dr_cr);
        $this->assertSame(100000, (int) $revenue->nominal);
    }
}
