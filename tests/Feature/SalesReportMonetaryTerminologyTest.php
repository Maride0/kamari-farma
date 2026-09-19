<?php

namespace Tests\Feature;

use App\Http\Controllers\Kasir\LaporanPenjualanController;
use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

class SalesReportMonetaryTerminologyTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_report_uses_pos_monetary_terms_and_pre_discount_subtotal(): void
    {
        $discounted = $this->transaction('TRX-REPORT-1', 100000, 10);
        $regular = $this->transaction('TRX-REPORT-2', 50000, 0);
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
            $this->assertStringContainsString('>Subtotal<', $template);
            $this->assertStringContainsString('>Diskon<', $template);
            $this->assertStringNotContainsString('>PPN<', $template);
            $this->assertStringContainsString('>Total<', $template);
            $this->assertStringNotContainsString('Jumlah Bruto', $template);
            $this->assertStringNotContainsString('Jumlah Neto', $template);
            $this->assertStringNotContainsString('Total Bersih', $template);
        }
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
}

class TestableSalesReportController extends LaporanPenjualanController
{
    public function prepare(Collection $transactions): void
    {
        $this->applyReportFields($transactions);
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
