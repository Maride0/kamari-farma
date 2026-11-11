<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\TransaksiPenjualan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PosServiceUnitPresentationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // These tests render in-memory billing snapshots; no database access is needed.
        DB::connection()->beforeExecuting(function () {
            throw new \RuntimeException('Presentation tests must not access the database.');
        });
    }

    private function transaction(): TransaksiPenjualan
    {
        return (new TransaksiPenjualan(['id_transaksi' => 'TRX-UNITS', 'id_rme' => 'RME-UNITS', 'status_pembayaran' => 'paid']))
            ->setRelation('eResep', null);
    }

    private function detail(string $code, ?string $snapshot, array $attributes = []): DetailTransaksi
    {
        $item = (new Item(['id_item' => $code, 'nama_item' => $code, 'tipe_item' => str_starts_with($code, 'JSA') ? 'jasa' : 'obat',
            'satuan' => 'CURRENT-MASTER-UNIT', 'harga_default' => 999999]))
            ->setRelation('itemUnits', new Collection);
        $detail = new DetailTransaksi($attributes + ['id_item' => $code, 'nama_item_snapshot' => $code,
            'satuan_snapshot' => $snapshot, 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'source' => 'manual']);
        $detail->id_detail = 123;

        return $detail->setRelation('item', $item)->setRelation('transaksiPenjualan', $this->transaction());
    }

    private function renderRow(DetailTransaksi $detail): string
    {
        return view('kasir.partials.pos-item-row', ['detail' => $detail, 'selected' => $this->transaction(), 'cartEditingDisabled' => true])->render();
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<html><body><table><tbody>'.$html.'</tbody></table></body></html>');

        return new \DOMXPath($dom);
    }

    public static function serviceUnits(): array
    {
        return [
            'consultation' => ['JSA001', 'layanan', 'layanan'],
            'lab' => ['JSA007', 'layanan', 'layanan'],
            'racikan fee' => ['JSA010', 'jasa', 'jasa'],
            'null snapshot' => ['JSA001', null, '-'],
            'empty snapshot' => ['JSA007', '', '-'],
            'whitespace snapshot' => ['JSA007', '   ', '-'],
            'historical snapshot wins over master' => ['JSA001', 'unit-lama', 'unit-lama'],
        ];
    }

    #[DataProvider('serviceUnits')]
    public function test_service_units_use_only_the_persisted_snapshot(string $code, ?string $snapshot, string $expected): void
    {
        $detail = $this->detail($code, $snapshot, $code === 'JSA010' ? ['source' => 'eresep', 'racikan_component_type' => 'fee'] : []);
        $before = $detail->getAttributes();
        $xpath = $this->xpath($this->renderRow($detail));
        $this->assertSame($expected, trim($xpath->query('//tbody/tr/td[4]')->item(0)->textContent));
        $this->assertSame('1', trim($xpath->query('//tbody/tr/td[3]')->item(0)->textContent));
        $this->assertStringContainsString('Rp 1.000', $xpath->query('//tbody/tr/td[5]')->item(0)->textContent);
        $this->assertSame($before, $detail->getAttributes());
    }

    public function test_medicine_and_material_unit_presentation_is_unchanged(): void
    {
        foreach ([['OBT039', 'tablet', []], ['ITM009', 'pcs', ['rme_layanan_material_id' => 29]],
            ['ITM005', 'lembar', ['source' => 'eresep', 'racikan_component_type' => 'packaging', 'e_resep_racikan_id' => 'G1']]] as [$code, $unit, $attributes]) {
            $xpath = $this->xpath($this->renderRow($this->detail($code, $unit, $attributes)));
            $this->assertSame(strtoupper($unit), trim($xpath->query('//tbody/tr/td[4]')->item(0)->textContent));
        }
    }

    public function test_two_racikan_groups_preserve_their_rows_and_one_shared_fee_with_its_unit(): void
    {
        $first = $this->detail('OBT039', 'tablet', ['source' => 'eresep', 'racikan_component_type' => 'ingredient', 'e_resep_racikan_ingredient_id' => 25]);
        $second = $this->detail('OBT020', 'tablet', ['source' => 'eresep', 'racikan_component_type' => 'ingredient', 'e_resep_racikan_ingredient_id' => 26]);
        $packaging = $this->detail('ITM005', 'lembar', ['source' => 'eresep', 'racikan_component_type' => 'packaging', 'e_resep_racikan_id' => 'G1']);
        $fee = $this->detail('JSA010', 'jasa', ['source' => 'eresep', 'racikan_component_type' => 'fee']);
        $groups = view('kasir.partials.racikan-billing', [
            'racikanIngredients' => collect([
                ['group_id' => 'G1', 'racikan_name' => 'Racikan A', 'detail' => $first, 'removed' => false],
                ['group_id' => 'G2', 'racikan_name' => 'Racikan B', 'detail' => $second, 'removed' => false],
            ]),
            'racikanGroupStates' => collect(), 'racikanGroupTotals' => collect(['G1' => 2000, 'G2' => 1000]),
            'cartItems' => collect([$first, $second, $packaging, $fee]),
            'selected' => $this->transaction(), 'cartEditingDisabled' => true,
        ])->render();
        $xpath = $this->xpath($groups.$this->renderRow($fee));
        $this->assertSame(2, $xpath->query('//tr[@data-racikan-group]')->length);
        $this->assertSame(2, $xpath->query('//tr[@data-racikan-component="ingredient"]')->length);
        $this->assertSame(1, $xpath->query('//tr[@data-racikan-component="packaging"]')->length);
        $this->assertSame(1, $xpath->query('//tr[@data-racikan-component="fee"]')->length);
        $this->assertSame('jasa', trim($xpath->query('//tr[@data-racikan-component="fee"]/td[4]')->item(0)->textContent));
        $this->assertSame(1, $xpath->query('//td[normalize-space()="jasa"]')->length);
        $this->assertSame(2, $xpath->query('//td[@data-racikan-group-total]')->length);
    }
}
