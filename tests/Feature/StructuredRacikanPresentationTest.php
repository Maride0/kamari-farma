<?php

namespace Tests\Feature;

use App\Models\{Dokter, EResep, Item, Kasir, Pasien, PrescriptionPickupQueue, Rme, TransaksiPenjualan, User};
use App\Services\{EResepService, PaymentService, PrescriptionPrintPresenter};
use App\Services\Kasir\RacikanIngredientImportService;
use App\View\RacikanPresentation;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StructuredRacikanPresentationTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    private Dokter $doctor;
    private EResep $rx;
    private $group;
    private $ingredient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->doctor=Dokter::firstOrFail();
        $rme=Rme::create(['id_rme'=>'S3-RME','id_pasien'=>Pasien::firstOrFail()->id_pasien,'id_dokter'=>$this->doctor->id_dokter,'tgl_kunjungan'=>today(),'status_rme'=>Rme::STATUS_CLAIMED]);
        $this->rx=EResep::create(['id_eresep'=>'S3-RX','id_rme'=>$rme->id_rme,'id_pasien'=>$rme->id_pasien,'tgl_eresep'=>today()]);
        $this->group=app(EResepService::class)->createRacikan($this->rx,$this->doctor,['nama_racikan'=>'Puyer S3','qty_hasil'=>'10'],
            [['id_item'=>'OBT039','dose_value'=>'125','dose_unit'=>'MG']]);
        $this->ingredient=$this->group->ingredients()->sole();
        $this->actingAs($this->doctor->user);
    }

    private function finalize(): void
    {
        app(EResepService::class)->finalize($this->rx,$this->doctor);
        $this->rx->refresh();
    }

    public function test_doctor_shows_dose_strength_equivalent_and_only_present_notes_from_snapshots(): void
    {
        $this->ingredient->update(['dosis'=>'Catatan khusus','catatan_item'=>'Catatan tambahan']);
        Item::findOrFail('OBT039')->update(['strength_value'=>'650']);
        $this->finalize();
        $before=$this->ingredient->fresh()->getAttributes();
        $html=$this->get(route('dokter.ui.eresep.show',$this->rx))->assertOk()
            ->assertSee('Dosis per Bungkus: 125 mg')->assertSee('Kekuatan Obat: 500 mg/TABLET')
            ->assertSee('Setara: 0,25 TABLET per bungkus')->assertSee('Catatan Bahan: Catatan khusus')
            ->assertSee('Catatan: Catatan tambahan')->assertDontSee('650 mg/TABLET')
            ->assertDontSee('0.250000000000')->assertDontSee('Catatan Bahan: -')->getContent();
        $this->assertSame($before,$this->ingredient->fresh()->getAttributes());
    }

    public function test_empty_ingredient_notes_are_hidden(): void
    {
        $this->finalize();
        $this->get(route('dokter.ui.eresep.show',$this->rx))->assertOk()->assertDontSee('Catatan Bahan:');
    }

    public function test_pdf_keeps_clinical_per_output_dose_and_snapshot_not_rounded_billed_quantity(): void
    {
        Item::findOrFail('OBT039')->update(['strength_value'=>'650']);
        $this->finalize();
        $data=app(PrescriptionPrintPresenter::class)->present($this->rx,$this->doctor);
        $html=view('dokter.ui.eresep_pdf',$data)->render();
        $this->assertStringContainsString('125 mg/bungkus',$html);
        $this->assertStringContainsString('(setara 0,25 TABLET/bungkus)',$html);
        $this->assertStringContainsString('500 mg/TABLET',$html);
        foreach(['650 mg/TABLET','3 TABLET','Ditagihkan','0.250000000000'] as $text)$this->assertStringNotContainsString($text,$html);
        $this->get(route('dokter.ui.eresep.print',$this->rx))->assertOk()->assertHeader('Content-Type','application/pdf');
    }

    private function cart(): TransaksiPenjualan
    {
        $this->finalize();
        $trx=TransaksiPenjualan::create(['id_transaksi'=>'S3-TRX','no_transaksi'=>'S3-TRX','id_kasir'=>Kasir::firstOrFail()->id_kasir,'id_pasien'=>$this->rx->id_pasien,
            'tgl_transaksi'=>today(),'subtotal'=>0,'diskon'=>0,'total'=>0]);
        app(RacikanIngredientImportService::class)->import($trx,$this->rx->id_eresep);
        return $trx->fresh();
    }

    public function test_pos_expanded_context_explains_unchanged_whole_billing(): void
    {
        $trx=$this->cart();
        Item::findOrFail('OBT039')->update(['strength_value'=>'650']);
        $this->actingAs(Kasir::firstOrFail()->user);
        $before=$trx->detailTransaksis()->orderBy('id_detail')->get()->toArray();
        $detail=$trx->detailTransaksis()->where('e_resep_racikan_ingredient_id',$this->ingredient->id)->sole();
        $this->assertSame(3,$detail->qty);
        $this->get(route('kasir.pos.index',['trx'=>$trx->id_transaksi]))->assertOk()
            ->assertSee('data-racikan-clinical',false)->assertSee('Dosis &amp; kebutuhan klinis',false)
            ->assertSee('Dosis: 125 mg/bungkus × 10 bungkus')->assertSee('Kebutuhan: 2,5 TABLET')
            ->assertSee('Ditagihkan: 3 TABLET')->assertSee('Kekuatan Obat: 500 mg/TABLET');
        $this->assertSame($before,$trx->detailTransaksis()->orderBy('id_detail')->get()->toArray());
    }

    public function test_pharmacy_distinguishes_prescribed_equivalent_batch_and_supplied_quantity(): void
    {
        $trx=$this->cart();
        $this->actingAs(Kasir::firstOrFail()->user);
        app(PaymentService::class)->payCash($trx->id_transaksi,$this->cashTenderFor($trx->id_transaksi));
        Item::findOrFail('OBT039')->update(['strength_value'=>'650']);
        $queue=PrescriptionPickupQueue::where('id_transaksi',$trx->id_transaksi)->sole();
        $before=$queue->getAttributes();
        $pharmacist=User::where('role','apoteker')->firstOrFail();
        $this->actingAs($pharmacist)->get(route('apoteker.queue.show',$queue))->assertOk()
            ->assertSee('Dosis Diresepkan')->assertSee('125 mg × 10 bungkus')
            ->assertSee('Setara')->assertSee('0,25 TABLET per bungkus')
            ->assertSee('Kebutuhan Fisik')->assertSee('2,5 TABLET untuk 10 bungkus')
            ->assertSee('Disiapkan / Ditagihkan')->assertSee('3 TABLET')
            ->assertSee('500 mg/TABLET')->assertDontSee('650 mg/TABLET');
        $this->assertSame($before,$queue->fresh()->getAttributes());
    }

    public static function decimals(): array
    {
        return [['0.500000000000','0,5'],['0.100000000000','0,1'],['2.500000000000','2,5'],['5.000000000000','5'],
            ['0.333333333333','0,333333333333'],['0.000000000000001000','0,000000000000001'],['10.000','10']];
    }

    #[DataProvider('decimals')]
    public function test_number_format_is_decimal_safe_and_never_hides_positive_tiny_values(string $input,string $expected): void
    {
        $this->assertSame($expected,RacikanPresentation::number($input));
    }

    public function test_legacy_never_infers_structured_dose_from_note_or_medicine_name(): void
    {
        $legacy=$this->group->ingredients()->create(['id_item'=>'OBT040','nama_item_snapshot'=>'Medicine 500 mg','qty'=>'0.5','satuan_snapshot'=>'TABLET','dosis'=>'250 mg note','urutan'=>2]);
        $this->assertNull(RacikanPresentation::structured($legacy));
        $this->finalize();
        $this->get(route('dokter.ui.eresep.show',$this->rx))->assertOk()->assertSee('0,5 TABLET per bungkus')->assertSee('Catatan Bahan: 250 mg note');
        $data=app(PrescriptionPrintPresenter::class)->present($this->rx,$this->doctor);
        $this->assertNull($data['compounds'][0]['ingredients'][1]['clinical']);
        $this->assertSame('0.5',$data['compounds'][0]['ingredients'][1]['quantity']);
        $html=view('dokter.ui.eresep_pdf',$data)->render();
        $this->assertStringContainsString('Catatan Bahan: 250 mg note',$html);
        $this->assertStringNotContainsString('250 mg note/TABLET',$html);
    }
}
