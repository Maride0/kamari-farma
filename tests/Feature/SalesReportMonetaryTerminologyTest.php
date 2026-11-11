<?php

namespace Tests\Feature;

use App\Http\Controllers\Kasir\LaporanPenjualanController;
use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesReportMonetaryTerminologyTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_report_uses_pos_monetary_terms_and_pre_discount_subtotal(): void
    {
        $discounted = $this->transaction('TRX-REPORT-1', 100000, 10);
        $regular = $this->transaction('TRX-REPORT-2', 50000, 0);
        $this->payment($discounted, 'cash', 'paid_by_customer', '2026-10-01 09:00:00');
        $this->payment($regular, 'qris', 'paid_by_customer', '2026-10-01 09:05:00');
        $discounted->load('pembayarans');
        $regular->load('pembayarans');
        $transactions = new Collection([$discounted, $regular]);

        $controller = new TestableSalesReportController;
        $controller->prepare($transactions);
        $summary = $controller->summary($transactions);

        $this->assertSame(100000, $discounted->jumlah_bruto);
        $this->assertSame(10000, $discounted->diskon_laporan);
        $this->assertSame(0, $discounted->ppn);
        $this->assertSame(90000, $discounted->jumlah_neto);
        $this->assertSame(0, $regular->diskon_laporan);
        $this->assertSame([
            'subtotal' => 150000,
            'diskon' => 10000,
            'ppn' => 0,
            'total' => 140000,
        ], $summary);
        $this->assertSame(
            $summary['total'],
            $summary['subtotal'] - $summary['diskon']
        );

        $response = $this->actingAs(User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]))->get(route('admin.laporan.penjualan'));

        $response->assertOk()
            ->assertSeeInOrder(['Subtotal', 'Diskon', 'Total'])
            ->assertDontSee('PPN')
            ->assertDontSee('Jumlah Bruto')
            ->assertDontSee('Jumlah Neto')
            ->assertDontSee('Total Bersih');

        $controller->preparePdf($transactions);
        $viewData = [
            'transactions' => $transactions,
            'periodLabel' => 'Semua Periode',
            'dailyLabel' => 'Total Penjualan Hari Ini',
            'dailyTotals' => $summary,
            'monthLabel' => 'Total Penjualan Bulan',
            'monthTotals' => $summary,
        ];

        foreach (['admin.laporan.penjualan-pdf', 'kasir.laporan.penjualan-pdf'] as $view) {
            $html = view($view, $viewData)->render();
            $this->assertStringContainsString('Subtotal', $html);
            $this->assertStringContainsString('Diskon', $html);
            $this->assertStringNotContainsString('PPN', $html);
            $this->assertStringContainsString('Total', $html);
            $this->assertStringNotContainsString('Jumlah Bruto', $html);
            $this->assertStringNotContainsString('Jumlah Neto', $html);
            $this->assertStringNotContainsString('Total Bersih', $html);
        }

        foreach (['admin', 'kasir'] as $area) {
            $template = file_get_contents(resource_path("views/{$area}/laporan/penjualan.blade.php"));
            $this->assertStringContainsString('>Subtotal sebelum diskon<', $template);
            $this->assertStringContainsString('>Diskon transaksi<', $template);
            $this->assertStringNotContainsString('>PPN<', $template);
            $this->assertStringContainsString('>Total tagihan setelah diskon<', $template);
            $this->assertStringNotContainsString('Jumlah Bruto', $template);
            $this->assertStringNotContainsString('Jumlah Neto', $template);
            $this->assertStringNotContainsString('Total Bersih', $template);
        }
    }

    public function test_sales_report_uses_successful_payment_date_and_excludes_unpaid_or_pending_rows(): void
    {
        $paid = $this->transaction('TRX-PAID-DATE', 100000, 0);
        $this->payment($paid, 'cash', 'paid_by_customer', '2026-10-02 10:00:00');

        $unpaid = $this->transaction('TRX-UNPAID-DATE', 200000, 0);
        $pending = $this->transaction('TRX-PENDING-DATE', 300000, 0);
        $this->payment($pending, 'qris', 'unpaid', null);

        $controller = new TestableSalesReportController;

        $september = $controller->query(['from' => '2026-09-01', 'to' => '2026-09-30'])->get();
        $october = $controller->query(['from' => '2026-10-01', 'to' => '2026-10-31'])->get();

        $this->assertSame([], $september->pluck('id_transaksi')->all());
        $this->assertSame([$paid->id_transaksi], $october->pluck('id_transaksi')->all());
        $this->assertNotContains($unpaid->id_transaksi, $october->pluck('id_transaksi')->all());
        $this->assertNotContains($pending->id_transaksi, $october->pluck('id_transaksi')->all());
    }

    public function test_qris_customer_payment_and_payout_remain_one_paid_sale(): void
    {
        $trx = $this->transaction('TRX-QRIS-PAID', 125000, 0);
        $payment = $this->payment($trx, 'qris', 'settled_to_bank', '2026-10-02 12:00:00');

        $controller = new TestableSalesReportController;
        $rows = $controller->query(['from' => '2026-10-01', 'to' => '2026-10-31'])->get();
        $this->assertSame([$trx->id_transaksi], $rows->pluck('id_transaksi')->all());

        // Multiple successful payment rows must not duplicate the transaction.
        Pembayaran::create([
            'id_pembayaran' => 'PAY-QRIS-SECOND',
            'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => 'qris',
            'status_pembayaran' => 'paid_by_customer',
            'tgl_pembayaran' => Carbon::parse('2026-10-02 12:01:00'),
            'gross_amount' => 125000,
            'net_amount' => 124125,
        ]);

        $rows = $controller->query(['from' => '2026-10-01', 'to' => '2026-10-31'])->get();
        $this->assertCount(1, $rows);
        $this->assertSame('PAY-QRIS-SECOND', $rows->first()->pembayarans->first()->id_pembayaran);
    }

    private function transaction(string $id, int $subtotal, float $discount): TransaksiPenjualan
    {
        Coa::firstOrCreate(['kode_akun' => '411'], [
            'nama_akun' => 'Penjualan Obat',
            'tipe' => 'revenue',
        ]);
        $item = Item::create([
            'id_item' => 'ITEM-'.$id,
            'nama_item' => 'Obat '.$id,
            'tipe_item' => 'obat',
            'satuan' => 'tablet',
            'harga_default' => $subtotal,
            'stok' => 10,
            'kode_akun_pendapatan' => '411',
            'is_active' => true,
        ]);
        $trx = TransaksiPenjualan::create([
            'id_transaksi' => $id,
            'no_transaksi' => $id,
            'tgl_transaksi' => now()->toDateString(),
            'subtotal' => $subtotal,
            'diskon' => $discount,
            'total' => $subtotal,
            'status_pembayaran' => 'unpaid',
        ]);
        DetailTransaksi::create([
            'id_transaksi' => $trx->id_transaksi,
            'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item,
            'satuan_snapshot' => 'tablet',
            'qty' => 1,
            'harga_satuan' => $subtotal,
            'subtotal' => $subtotal,
            'kode_akun_pendapatan' => '411',
            'source' => 'manual',
        ]);

        return $trx->load(['detailTransaksis.item', 'pembayarans']);
    }

    private function payment(TransaksiPenjualan $trx, string $method, string $status, ?string $paidAt): Pembayaran
    {
        return Pembayaran::create([
            'id_pembayaran' => 'PAY-'.substr($trx->id_transaksi, -20),
            'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => $method,
            'status_pembayaran' => $status,
            'tgl_pembayaran' => $paidAt ? Carbon::parse($paidAt) : null,
            'gross_amount' => $trx->subtotal,
            'net_amount' => $trx->subtotal,
        ]);
    }
}

class TestableSalesReportController extends LaporanPenjualanController
{
    public function prepare(Collection $transactions): void
    {
        $this->applyReportFields($transactions);
    }

    public function query(array $filters)
    {
        return $this->buildReportQuery($filters);
    }

    public function preparePdf(Collection $transactions): void
    {
        $this->applyPdfFields($transactions);
    }

    public function summary(Collection $transactions): array
    {
        return $this->summarizePdfTotals($transactions);
    }
}
