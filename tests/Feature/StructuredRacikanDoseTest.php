<?php

namespace Tests\Feature;

use App\Models\{DetailTransaksi, Dokter, EResep, EResepRacikan, EResepRacikanIngredient, Item, ItemUnit, Kasir, Pasien, Rme, TransaksiPenjualan};
use App\Services\{EResepService, RacikanDoseCalculator};
use App\Services\Kasir\RacikanIngredientImportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StructuredRacikanDoseTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    private Dokter $doctor;
    private EResep $rx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->doctor = Dokter::firstOrFail();
        $rme = Rme::create(['id_rme' => 'S2B-RME', 'id_pasien' => Pasien::firstOrFail()->id_pasien,
            'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => Rme::STATUS_CLAIMED]);
        $this->rx = EResep::create(['id_eresep' => 'S2B-RX', 'id_rme' => $rme->id_rme, 'id_pasien' => $rme->id_pasien, 'tgl_eresep' => today()]);
        $this->actingAs($this->doctor->user);
    }

    private function payload(array $row = [], string $output = '10'): array
    {
        return ['nama_racikan' => 'Structured test', 'qty_hasil' => $output,
            'ingredients' => [array_merge(['id_item' => 'OBT039', 'dose_value' => '250', 'dose_unit' => 'MG'], $row)]];
    }

    private function create(array $row = [], string $output = '10'): EResepRacikan
    {
        $payload = $this->payload($row, $output);
        $this->post(route('dokter.ui.eresep.racikan.store', $this->rx), $payload)->assertSessionHasNoErrors();

        return $this->rx->racikans()->latest('id_racikan')->firstOrFail();
    }

    public function test_dedicated_search_is_eligible_only_and_ordinary_search_is_unchanged(): void
    {
        foreach (['PARACETAMOL' => 'OBT039', 'CEFADROXIL' => 'OBT030'] as $q => $id) {
            $this->getJson(route('dokter.ui.items.racikan-search', ['q' => $q]))->assertOk()->assertJsonPath('0.id_item', $id)->assertJsonPath('0.strength_unit', 'MG');
        }
        $this->getJson(route('dokter.ui.items.racikan-search', ['q' => 'CO-AMOXICLAV']))->assertExactJson([]);
        $this->getJson(route('dokter.ui.items.search', ['q' => 'CO-AMOXICLAV']))->assertOk()->assertJsonPath('0.id_item', 'OBT024');
        // Defense against corrupt enabled master data, not merely an enabled flag filter.
        DB::table('items')->where('id_item', 'OBT039')->update(['strength_unit' => 'IU']);
        $this->getJson(route('dokter.ui.items.racikan-search', ['q' => 'PARACETAMOL']))->assertExactJson([]);
        $this->actingAs(Kasir::firstOrFail()->user)->getJson(route('dokter.ui.items.racikan-search', ['q' => 'A']))->assertForbidden();
    }

    public function test_new_row_snapshots_server_master_and_derives_qty_without_replacing_notes(): void
    {
        $group = $this->create(['dosis' => 'A note', 'catatan_item' => 'Other note']);
        $row = $group->ingredients()->sole();
        $this->assertTrue($row->isStructuredDose());
        $this->assertFalse($row->isLegacyManual());
        $this->assertSame('250.000000', $row->dose_value);
        $this->assertSame('500.000000', $row->strength_value_snapshot);
        $this->assertSame('MG', $row->strength_unit_snapshot);
        $this->assertSame('TABLET', $row->strength_denominator_snapshot);
        $this->assertSame('TABLET', $row->satuan_snapshot);
        $this->assertSame('0.500000000000', $row->qty);
        $this->assertSame('A note', $row->dosis);
        $this->assertSame('Other note', $row->catatan_item);
    }

    public static function invalidNew(): array
    {
        return [
            [['id_item' => 'OBT024']], [['qty' => '0.5']], [['strength_value_snapshot' => '1']],
            [['strength_unit_snapshot' => 'MG']], [['strength_denominator_snapshot' => 'TABLET']],
            [['dose_value' => '0']], [['dose_value' => '-1']], [['dose_value' => '0.0000001']],
            [['dose_value' => 'no']], [['dose_unit' => 'IU']], [['dose_value' => '1000000']],
        ];
    }

    #[DataProvider('invalidNew')]
    public function test_invalid_or_spoofed_new_rows_fail_atomically(array $changes): void
    {
        $before = EResepRacikanIngredient::count();
        $this->post(route('dokter.ui.eresep.racikan.store', $this->rx), $this->payload($changes))->assertSessionHasErrors();
        $this->assertSame($before, EResepRacikanIngredient::count());
        $this->assertSame(0, $this->rx->racikans()->count());
    }

    public function test_new_manual_payload_is_rejected(): void
    {
        $payload = $this->payload();
        $payload['ingredients'] = [['id_item' => 'OBT039', 'qty' => '0.5', 'satuan_snapshot' => 'TABLET']];
        $this->post(route('dokter.ui.eresep.racikan.store', $this->rx), $payload)->assertSessionHasErrors('racikan');
    }

    public static function ratios(): array
    {
        return [['250','500','10','5',5], ['50','500','10','1',1], ['125','500','10','5/2',3],
            ['2','3','3','2',2], ['0.000001','999999','1','1/999999000000',1], ['0.000001','999999','0.001','1/999999000000000',1]];
    }

    #[DataProvider('ratios')]
    public function test_exact_batch_and_whole_ceiling(string $dose, string $strength, string $output, string $exact, int $billed): void
    {
        $calc = app(RacikanDoseCalculator::class);
        $this->assertSame($exact, (string) $calc->batch($dose, $strength, $output));
        $this->assertSame($billed, $calc->billed($dose, $strength, $output));
        $this->assertGreaterThan(0, (float) $calc->cache($dose, $strength));
    }

    public function test_tiny_positive_batch_is_not_displayed_as_zero_in_pharmacy(): void
    {
        Item::findOrFail('OBT039')->update(['strength_value'=>'999999']);
        $row=$this->create(['dose_value'=>'0.000001'],'0.001')->ingredients()->sole();
        $this->assertSame('0.000000000001',$row->qty);
        $this->assertSame('0.000000000000001',app(\App\Services\PharmacyPickupQueueService::class)->clinicalBatchUsage($row));
        $this->assertSame(1,app(RacikanDoseCalculator::class)->billed($row->dose_value,$row->strength_value_snapshot,$row->racikan->qty_hasil));
    }

    public function test_existing_structured_id_and_snapshots_survive_strength_edit_and_output_change(): void
    {
        $group = $this->create(); $row = $group->ingredients()->sole(); $id = $row->id;
        Item::findOrFail('OBT039')->update(['strength_value' => '100']);
        $payload = $this->payload(['ingredient_id' => $id, 'dose_value' => '125'], '20');
        $this->put(route('dokter.ui.eresep.racikan.update', [$this->rx, $group]), $payload)->assertSessionHasNoErrors();
        $row->refresh();
        $this->assertSame($id, $group->ingredients()->sole()->id);
        $this->assertSame('500.000000', $row->strength_value_snapshot);
        $this->assertSame('0.250000000000', $row->qty);
        $this->assertSame(5, app(RacikanDoseCalculator::class)->billed($row->dose_value, $row->strength_value_snapshot, $group->fresh()->qty_hasil));
        $payload['ingredients'][0]['id_item'] = 'OBT030';
        $this->put(route('dokter.ui.eresep.racikan.update', [$this->rx, $group]), $payload)->assertSessionHasErrors('racikan');
    }

    public function test_legacy_edits_remain_manual_but_added_row_must_be_structured(): void
    {
        $group = EResepRacikan::create(['id_racikan' => 'LEGACY-S2B', 'id_eresep' => $this->rx->id_eresep,
            'nama_racikan' => 'Legacy', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
        $legacy = $group->ingredients()->create(['id_item' => 'OBT040', 'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'nama_item_snapshot' => 'Legacy name']);
        $payload = $this->payload();
        $payload['ingredients'] = [['ingredient_id' => $legacy->id, 'id_item' => 'OBT040', 'qty' => '0.25', 'satuan_snapshot' => 'tablet'], $payload['ingredients'][0]];
        $this->put(route('dokter.ui.eresep.racikan.update', [$this->rx, $group]), $payload)->assertSessionHasNoErrors();
        $this->assertTrue($legacy->refresh()->isLegacyManual());
        $this->assertSame('0.250', $legacy->qty);
        $this->assertSame('Legacy name', $legacy->nama_item_snapshot);
        $this->assertTrue($group->ingredients()->where('id','!=',$legacy->id)->sole()->isStructuredDose());
        $payload['ingredients'][0]['dose_value'] = '50';
        $this->put(route('dokter.ui.eresep.racikan.update', [$this->rx, $group]), $payload)->assertSessionHasErrors('racikan');
    }

    public function test_partial_structured_model_state_is_invalid_and_qty_cache_has_twelve_decimals(): void
    {
        $row = $this->create(['dose_value' => '1'])->ingredients()->sole();
        $this->assertSame('0.002000000000', $row->qty);
        $this->expectException(\RuntimeException::class);
        $row->update(['strength_unit_snapshot' => null]);
    }

    public function test_recurring_ratio_import_uses_exact_operands_not_cache_and_preserves_price_stock_packaging_fee(): void
    {
        $item = Item::findOrFail('OBT039'); $item->update(['strength_value' => '3', 'stok' => 100]);
        $group = $this->create(['dose_value' => '2'], '3'); $row = $group->ingredients()->sole();
        $this->assertSame('0.666666666667', $row->qty);
        $this->assertSame('2', app(\App\Services\PharmacyPickupQueueService::class)->clinicalBatchUsage($row));
        $this->rx->forceFill(['status_eresep' => 'final'])->save();
        $trx = TransaksiPenjualan::create(['id_transaksi'=>'S2B-TRX','no_transaksi'=>'S2B-TRX','id_kasir'=>Kasir::firstOrFail()->id_kasir,
            'id_pasien'=>$this->rx->id_pasien,'tgl_transaksi'=>today(),'status_pembayaran'=>'unpaid','subtotal'=>0,'diskon'=>0,'total'=>0]);
        $result = app(RacikanIngredientImportService::class)->import($trx, $this->rx->id_eresep);
        $this->assertSame(1,$result['added']);
        $detail = $trx->detailTransaksis()->where('e_resep_racikan_ingredient_id',$row->id)->sole();
        $this->assertSame(2,$detail->qty);
        $this->assertSame(1,$detail->stock_factor_snapshot);
        $this->assertSame('TABLET',$detail->satuan_snapshot);
        $this->assertSame((int)$item->harga_default,$detail->harga_satuan);
        $this->assertSame(2*$detail->harga_satuan,$detail->subtotal);
        $this->assertSame(100,$item->fresh()->stok); // unchanged until existing payment/posting flow
        $this->assertSame(1,$trx->detailTransaksis()->where('racikan_component_type','fee')->count());
        $again = app(RacikanIngredientImportService::class)->import($trx,$this->rx->id_eresep);
        $this->assertSame(0,$again['added']);
        $this->assertSame(3, $trx->detailTransaksis()->where('racikan_component_type', 'packaging')->sole()->qty);
        $this->actingAs(Kasir::firstOrFail()->user);
        $payment = app(\App\Services\PaymentService::class)->payCash($trx->id_transaksi, $this->cashTenderFor($trx->id_transaksi));
        $this->assertSame(98, $item->fresh()->stok);
        $entries = \App\Models\JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertSame($entries->where('posisi_dr_cr','D')->sum('nominal'), $entries->where('posisi_dr_cr','K')->sum('nominal'));
        app(\App\Services\PaymentService::class)->payCash($trx->id_transaksi, $this->cashTenderFor($trx->id_transaksi));
        $this->assertSame(98, $item->fresh()->stok);
    }

    public function test_incompatible_master_base_rejected_but_changed_strength_is_allowed_at_import(): void
    {
        $group = $this->create(); $this->rx->forceFill(['status_eresep'=>'final'])->save();
        $trx = TransaksiPenjualan::create(['id_transaksi'=>'S2B-BAD','no_transaksi'=>'S2B-BAD','id_kasir'=>Kasir::firstOrFail()->id_kasir,
            'tgl_transaksi'=>today(),'status_pembayaran'=>'unpaid','subtotal'=>0,'diskon'=>0,'total'=>0]);
        $unit = ItemUnit::where('id_item','OBT039')->where('factor_to_base',1)->sole();
        DB::table('item_units')->where('id',$unit->id)->update(['factor_to_base'=>2]);
        $this->expectException(\RuntimeException::class);
        app(RacikanIngredientImportService::class)->import($trx,$this->rx->id_eresep);
    }

    public function test_multiple_structured_groups_keep_base_price_packaging_and_one_transaction_fee(): void
    {
        $first = $this->create(['id_item' => 'OBT019', 'dose_value' => '25']);
        $second = $this->create(['id_item' => 'OBT019', 'dose_value' => '50']);
        $this->rx->forceFill(['status_eresep' => 'final'])->save();
        $trx=TransaksiPenjualan::create(['id_transaksi'=>'S2B-MULTI','no_transaksi'=>'S2B-MULTI','id_kasir'=>Kasir::firstOrFail()->id_kasir,
            'tgl_transaksi'=>today(),'status_pembayaran'=>'unpaid','subtotal'=>0,'diskon'=>0,'total'=>0]);
        app(RacikanIngredientImportService::class)->import($trx,$this->rx->id_eresep);
        $details=$trx->detailTransaksis()->where('racikan_component_type','ingredient')->orderBy('id_detail')->get();
        $this->assertSame([3,5],$details->pluck('qty')->all());
        $price=(int) round(Item::findOrFail('OBT019')->harga_default / 10);
        foreach($details as $detail) {
            $this->assertSame($price,$detail->harga_satuan);
            $this->assertSame(1,$detail->stock_factor_snapshot);
            $this->assertSame($price*$detail->qty,$detail->subtotal);
        }
        $this->assertSame(1,$trx->detailTransaksis()->where('racikan_component_type','fee')->count());
        $this->assertSame(20,(int)$trx->detailTransaksis()->where('racikan_component_type','packaging')->sum('qty'));
    }

    public function test_rounded_batch_base_billing_uses_snapshot_strength_after_master_strength_changes(): void
    {
        $group = $this->create(['dose_value' => '125']); $row = $group->ingredients()->sole();
        Item::findOrFail('OBT039')->update(['strength_value' => '250']);
        $this->rx->forceFill(['status_eresep' => 'final'])->save();
        $trx = TransaksiPenjualan::create(['id_transaksi'=>'S2B-ROUND','no_transaksi'=>'S2B-ROUND','id_kasir'=>Kasir::firstOrFail()->id_kasir,
            'tgl_transaksi'=>today(),'status_pembayaran'=>'unpaid','subtotal'=>0,'diskon'=>0,'total'=>0]);
        app(RacikanIngredientImportService::class)->import($trx, $this->rx->id_eresep);
        $this->assertSame(3, $trx->detailTransaksis()->where('e_resep_racikan_ingredient_id',$row->id)->sole()->qty);
        $this->assertSame('500.000000', $row->fresh()->strength_value_snapshot);
    }

    public function test_partial_database_snapshot_is_rejected_at_import(): void
    {
        $row=$this->create()->ingredients()->sole();
        DB::table('e_resep_racikan_ingredients')->where('id',$row->id)->update(['dose_unit'=>null]);
        $this->rx->forceFill(['status_eresep'=>'final'])->save();
        $trx=TransaksiPenjualan::create(['id_transaksi'=>'S2B-PART','no_transaksi'=>'S2B-PART','id_kasir'=>Kasir::firstOrFail()->id_kasir,
            'tgl_transaksi'=>today(),'status_pembayaran'=>'unpaid','subtotal'=>0,'diskon'=>0,'total'=>0]);
        $this->expectException(\RuntimeException::class);
        app(RacikanIngredientImportService::class)->import($trx,$this->rx->id_eresep);
    }

    public function test_migration_round_trip_preserves_legacy_data_and_nullable_mode(): void
    {
        $group=EResepRacikan::create(['id_racikan'=>'S2B-MIG','id_eresep'=>$this->rx->id_eresep,'nama_racikan'=>'Legacy','qty_hasil'=>10,'satuan_hasil_snapshot'=>'bungkus']);
        $row=$group->ingredients()->create(['id_item'=>'OBT039','qty'=>'0.125','satuan_snapshot'=>'tablet','nama_item_snapshot'=>'Old name']);
        $before=$row->fresh()->getAttributes();
        $migration=require database_path('migrations/2026_10_21_100000_add_structured_dose_to_racikan_ingredients.php');
        $migration->down(); $migration->up();
        $after=$row->fresh();
        $this->assertSame($before,$after->getAttributes());
        $this->assertTrue($after->isLegacyManual());
    }

    public function test_ui_has_structured_only_new_rows_and_legacy_row_remains_manual(): void
    {
        $group = $this->create();
        $html = $this->get(route('dokter.ui.eresep.show',$this->rx))->assertOk()->assertSee('Dosis per Bungkus')->assertSee('Kekuatan Obat')->assertSee('data-equivalent-preview',false)->getContent();
        $dom=new \DOMDocument; @$dom->loadHTML($html); $x=new \DOMXPath($dom);
        $this->assertSame(0,$x->query('//template[@id="racikan-ingredient-template"]//input[contains(@name,"[qty]")]')->length);
        $this->assertStringContainsString(route('dokter.ui.items.racikan-search'),$html);
        $this->assertSame(1,$x->query('//form[@data-racikan-id="'.$group->id_racikan.'"]//input[@data-ingredient-id]')->length);
        $this->rx->forceFill(['status_eresep'=>'final'])->save();
        $this->get(route('dokter.ui.eresep.show',$this->rx))->assertSee('250 mg per bungkus')->assertSee('Setara')->assertDontSee('Simpan Racikan');
        $document=app(\App\Services\PrescriptionPrintPresenter::class)->present($this->rx,$this->doctor);
        $this->assertSame('250',$document['compounds'][0]['ingredients'][0]['requested_dose']);
        $this->assertStringContainsString('250 mg per bungkus (setara 0.5 TABLET)', view('dokter.ui.eresep_pdf', $document)->render());
    }
}
