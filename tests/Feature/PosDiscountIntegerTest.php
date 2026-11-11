<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosDiscountIntegerTest extends TestCase
{
    use RefreshDatabase;

    public function test_integer_discount_endpoint_preserves_totals_and_rejects_decimals_without_mutation(): void
    {
        $fixture = $this->fixture();
        $this->actingAs($fixture['cashier']->user);
        $url = route('kasir.pos.transaksi.discount', $fixture['trx']);

        foreach ([0, 5, 9, 10, 100] as $percent) {
            $this->post($url, ['discount_percent' => (string) $percent])->assertSessionHasNoErrors();
            $trx = $fixture['trx']->fresh();
            $this->assertSame($percent, $trx->diskon);
            $this->assertSame(2000 - (int) round(2000 * $percent / 100), (int) $trx->total);
        }
        $this->post($url, ['discount_percent' => '9'])->assertSessionHasNoErrors();
        foreach (['9.5', '9.99', '-1', '101', 'invalid'] as $invalid) {
            $before = $this->snapshot($fixture);
            $this->post($url, ['discount_percent' => $invalid])->assertSessionHasErrors('discount_percent');
            $this->assertSame($before, $this->snapshot($fixture));
        }
    }

    private function fixture(): array
    {
        DB::table('coas')->insert(['kode_akun' => '411', 'nama_akun' => 'Penjualan Obat']);
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $cashier = Kasir::create(['id_kasir' => 'KSR-DISCOUNT', 'user_id' => $user->id]);
        $item = Item::create([
            'id_item' => 'ITEM-DISCOUNT', 'nama_item' => 'Obat Uji', 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 100,
            'kode_akun_pendapatan' => '411', 'is_active' => true,
        ]);
        $trx = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-DISCOUNT', 'no_transaksi' => 'TRX-DISCOUNT',
            'id_kasir' => $cashier->id_kasir, 'tgl_transaksi' => now()->toDateString(),
            'subtotal' => 2000, 'diskon' => 0, 'total' => 2000, 'status_pembayaran' => 'unpaid',
        ]);
        DetailTransaksi::create([
            'id_transaksi' => $trx->id_transaksi, 'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => 'tablet',
            'qty' => 2, 'harga_satuan' => 1000, 'subtotal' => 2000,
            'kode_akun_pendapatan' => '411', 'source' => 'manual',
        ]);

        return compact('cashier', 'item', 'trx');
    }

    private function snapshot(array $fixture): array
    {
        return [
            $fixture['trx']->fresh()->toArray(), $fixture['item']->fresh()->toArray(),
            DB::table('detail_transaksis')->get()->map(fn ($row) => (array) $row)->all(),
            DB::table('pembayarans')->get()->map(fn ($row) => (array) $row)->all(), DB::table('jurnal_entries')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }
}
