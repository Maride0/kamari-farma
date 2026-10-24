<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\JurnalEntry;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\PrescriptionPickupQueue;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\RmeLayananMaterial;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\RmeMaterialImportService;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use App\Services\TransaksiPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RmeMaterialPosImportTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    private TransaksiPenjualan $trx;

    private Rme $rme;

    private RmeLayanan $service;

    private RmeLayananMaterial $material;

    private Item $item;

    private ItemUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas / Bank', '411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi',
            '413' => 'Pendapatan Tindakan', '417' => 'Penjualan Bahan/Alat Medis', '414' => 'Potongan Penjualan',
            '212' => 'Utang Jasa Dokter', '213' => 'PPN Keluaran', '511' => 'Beban Komisi Dokter', '113' => 'Dana QRIS dalam Settlement'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => (string) $code], ['nama_akun' => $name, 'tipe' => 'pendapatan']);
        }
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active', 'email_verified_at' => now()]);
        Kasir::create(['id_kasir' => 'KS-M2', 'user_id' => $user->id, 'shift_jaga' => 1]);
        $this->actingAs($user);
        $doctor = Dokter::create(['id_dokter' => 'DR-M2', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id, 'spesialisasi' => 'umum']);
        Pasien::create(['id_pasien' => 'PS-M2', 'no_rm' => 'RM-M2', 'nama_pasien' => 'Material Patient', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $this->rme = Rme::create(['id_rme' => 'RME-M2', 'id_pasien' => 'PS-M2', 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => Rme::STATUS_FINAL]);
        Item::create(['id_item' => 'JSA001', 'nama_item' => 'KONSULTASI DOKTER', 'tipe_item' => 'jasa', 'satuan' => 'layanan', 'harga_default' => 100000, 'stok' => 0, 'is_active' => true, 'kode_akun_pendapatan' => '412']);
        Item::create(['id_item' => 'JSA-NEB', 'nama_item' => 'NEBULIZER', 'tipe_item' => 'jasa', 'satuan' => 'layanan', 'harga_default' => 10000, 'stok' => 0, 'is_active' => true, 'kode_akun_pendapatan' => '413']);
        $this->service = $this->rme->layanan()->create(['id_item' => 'JSA-NEB', 'nama_layanan' => 'NEBULIZER', 'jenis_layanan' => 'tindakan', 'qty' => 3, 'tarif' => 10000, 'kode_akun_pendapatan_snapshot' => '413']);
        $this->item = Item::create(['id_item' => 'ITM-M2', 'nama_item' => 'Masker Nebulizer', 'tipe_item' => 'lainnya', 'satuan' => 'PCS', 'harga_default' => 1000, 'stok' => 1000, 'is_active' => true, 'kode_akun_pendapatan' => '417']);
        $this->unit = $this->unit($this->item, 'PCS', 1, true);
        $this->material = $this->source();
        $this->trx = $this->transaction('TRX-M2');
        $this->parentDetail($this->trx);
    }

    public function test_final_material_import_persists_provenance_snapshots_and_total_usage_without_multiplier(): void
    {
        $before = $this->material->fresh()->getAttributes();
        $this->postJson($this->url(), ['id_rme' => $this->rme->id_rme])->assertOk()->assertJson(['added' => 1, 'resolved' => true]);
        $detail = $this->detail();
        $this->assertSame($this->material->id, $detail->rme_layanan_material_id);
        $this->assertSame('ITM-M2', $detail->id_item);
        foreach (['rme_layanan_id', 'eresep_item_id', 'e_resep_racikan_ingredient_id', 'e_resep_racikan_id', 'racikan_component_type'] as $field) {
            $this->assertNull($detail->{$field});
        }
        $this->assertSame('manual', $detail->source);
        $this->assertSame('Clinical mask', $detail->nama_item_snapshot);
        $this->assertSame('pcs', $detail->satuan_snapshot);
        $this->assertSame(2, $detail->qty); // Service qty is 3; material qty already is total usage.
        $this->assertSame(1000, $detail->harga_satuan);
        $this->assertSame(2000, $detail->subtotal);
        $this->assertSame('417', $detail->kode_akun_pendapatan);
        $this->assertSame(1, $detail->stock_factor_snapshot);
        $this->assertSame('lainnya', $detail->item_type_snapshot);
        $this->assertSame('automatic', $detail->billing_resolution);
        $this->assertSame(32000, $this->trx->refresh()->total);
        $this->assertSame(1000, $this->item->refresh()->stok);
        $this->assertSame($before, $this->material->fresh()->getAttributes());
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    #[DataProvider('nonFinalStates')]
    public function test_nonfinal_rme_is_rejected(string $status): void
    {
        $this->rme->update(['status_rme' => $status]);
        $this->postJson($this->url(), ['id_rme' => $this->rme->id_rme])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 1);
    }

    public static function nonFinalStates(): array
    {
        return [['draft'], ['claimed']];
    }

    #[DataProvider('unresolvedCases')]
    public function test_fractional_unknown_and_nonwhole_conversion_require_manual_resolution(string $qty, string $unit): void
    {
        $this->material->update(['qty' => $qty, 'satuan_snapshot' => $unit]);
        if ($unit === 'BOX') {
            $this->unit->update(['is_default' => false]);
            $this->unit($this->item, 'BOX', 10, true);
        }
        $result = $this->import();
        $this->assertSame([$this->material->id], $result['unresolved']);
        $this->assertSame(0, $result['added']);
        $this->assertDatabaseCount('detail_transaksis', 1);
    }

    public static function unresolvedCases(): array
    {
        return [['0.5', 'PCS'], ['2', 'historical-unit'], ['0.5', 'BOX']];
    }

    public function test_manual_resolution_uses_owned_unit_and_selected_unit_price(): void
    {
        $this->material->update(['qty' => '0.500']);
        $box = $this->unit($this->item, 'BOX', 10, false);
        $this->postJson($this->url(), $this->manualPayload($box->id, 1))->assertOk()->assertJsonPath('resolved', true);
        $detail = $this->detail();
        $this->assertSame('manual', $detail->billing_resolution);
        $this->assertSame('box', $detail->satuan_snapshot);
        $this->assertSame(1, $detail->qty);
        $this->assertSame(10, $detail->stock_factor_snapshot);
        $this->assertSame(10000, $detail->harga_satuan);
        $this->assertSame('0.500', $this->material->refresh()->qty);
    }

    public function test_foreign_item_unit_and_item_substitution_are_rejected(): void
    {
        $foreign = $this->otherItem();
        $foreignUnit = $this->unit($foreign, 'PCS', 1, true);
        $this->postJson($this->url(), $this->manualPayload($foreignUnit->id, 1))->assertUnprocessable();
        $payload = $this->manualPayload($this->unit->id, 1);
        $payload['manual'][$this->material->id]['id_item'] = $foreign->id_item;
        $this->postJson($this->url(), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 1);
    }

    #[DataProvider('invalidQuantities')]
    public function test_manual_quantity_must_be_positive_whole(mixed $qty): void
    {
        $this->postJson($this->url(), $this->manualPayload($this->unit->id, $qty))->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 1);
    }

    public static function invalidQuantities(): array
    {
        return [[0], [-1], [0.5], ['1.5'], [2147483648]];
    }

    public function test_retry_preserves_manual_resolution_and_all_snapshots(): void
    {
        $this->material->update(['qty' => '0.500']);
        $this->import([$this->material->id => ['item_unit_id' => $this->unit->id, 'qty' => 4]]);
        $before = $this->detail()->getAttributes();
        $this->item->update(['nama_item' => 'Changed', 'harga_default' => 9000, 'kode_akun_pendapatan' => '411']);
        $this->assertSame(0, $this->import()['added']);
        $this->assertSame($before, $this->detail()->getAttributes());
        $this->assertDatabaseCount('detail_transaksis', 2);
    }

    public function test_distinct_material_sources_with_same_item_are_separate(): void
    {
        $second = $this->source();
        $this->import();
        $this->assertSame(2, $this->trx->detailTransaksis()->whereNotNull('rme_layanan_material_id')->count());
        $this->assertEqualsCanonicalizing([$this->material->id, $second->id], $this->trx->detailTransaksis()->whereNotNull('rme_layanan_material_id')->pluck('rme_layanan_material_id')->all());
    }

    public function test_manual_same_item_stays_separate_and_generic_add_does_not_merge_material(): void
    {
        $this->import();
        $before = $this->detail()->getAttributes();
        $this->post(route('kasir.pos.items.add', $this->trx), ['id_item' => $this->item->id_item])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->detail()->getAttributes());
        $manual = $this->trx->detailTransaksis()->where('id_item', $this->item->id_item)->whereNull('rme_layanan_material_id')->sole();
        $this->assertSame(1, $manual->qty);
        $this->post(route('kasir.pos.items.add', $this->trx), ['id_item' => $this->item->id_item])->assertSessionHasNoErrors();
        $this->assertSame(2, $manual->refresh()->qty);
        $this->assertSame(2, $this->detail()->qty);
    }

    public function test_ordinary_and_racikan_same_item_sources_do_not_merge_with_material(): void
    {
        EResep::create(['id_eresep' => 'ER-M2', 'id_rme' => $this->rme->id_rme, 'tgl_eresep' => today()]);
        $source = EResepItem::create(['id_eresep' => 'ER-M2', 'id_item' => $this->item->id_item, 'qty' => 1]);
        $ordinary = $this->line(['source' => 'eresep', 'eresep_item_id' => $source->id]);
        EResepRacikan::create(['id_racikan' => 'RAC-M2', 'id_eresep' => 'ER-M2', 'nama_racikan' => 'Racikan', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'bungkus']);
        $ingredient = EResepRacikanIngredient::create(['id_racikan' => 'RAC-M2', 'id_item' => $this->item->id_item, 'nama_item_snapshot' => 'Material', 'satuan_snapshot' => 'pcs', 'qty' => 1]);
        $racikan = $this->line(['source' => 'eresep', 'racikan_component_type' => 'ingredient', 'e_resep_racikan_ingredient_id' => $ingredient->id, 'stock_factor_snapshot' => 1]);
        $this->import();
        $this->assertSame(3, $this->trx->detailTransaksis()->where('id_item', $this->item->id_item)->count());
        $this->assertSame(1, $ordinary->refresh()->qty);
        $this->assertSame(1, $racikan->refresh()->qty);
        $this->assertSame(2, $this->detail()->qty);
    }

    public function test_existing_draft_reconciliation_adds_material_without_new_transaction_or_duplicate_services(): void
    {
        $parent = $this->trx->detailTransaksis()->where('rme_layanan_id', $this->service->id)->sole();
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $this->rme->id_rme, 'selected_transaksi_id' => $this->trx->id_transaksi])->assertSessionHasNoErrors();
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $this->rme->id_rme, 'selected_transaksi_id' => $this->trx->id_transaksi])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('transaksi_penjualans', 1);
        $this->assertSame(1, $this->trx->detailTransaksis()->where('rme_layanan_id', $this->service->id)->count());
        $this->assertSame($parent->id_detail, $parent->fresh()->id_detail);
        $this->assertSame(10000, $parent->fresh()->harga_satuan);
        $this->assertSame(1, $this->trx->detailTransaksis()->where('id_item', 'JSA001')->count());
        $this->assertSame(1, $this->trx->detailTransaksis()->where('rme_layanan_material_id', $this->material->id)->count());
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->assertSee('NEBULIZER')->assertSee('data-rme-material-row', false)->assertDontSee('Material Tindakan &amp; Layanan', false);
    }

    public function test_material_rows_are_inline_under_parent_without_generic_controls(): void
    {
        $this->import();
        $response = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk();
        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, 'data-rme-material-row'));
        $this->assertLessThan(strpos($html, 'data-rme-material-row'), strpos($html, 'NEBULIZER'));
        $row = explode('</tr>', explode('data-rme-material-row>', $html, 2)[1], 2)[0];
        $this->assertStringContainsString('Clinical mask', $row);
        $this->assertStringNotContainsString('Otomatis', $row);
        $this->assertStringNotContainsString('Manual', $row);
        $this->assertStringNotContainsString('Pemakaian tercatat', $row);
        $this->assertStringNotContainsString('data-qty-form', $row);
        $this->assertStringNotContainsString('remove-item', $row);
        $response->assertDontSee('Material Tindakan &amp; Layanan', false);
    }

    public function test_unresolved_material_has_compact_inline_resolution_controls(): void
    {
        $this->material->update(['qty' => '0.500']);
        $this->import();
        $response = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk();
        $response->assertSee('Perlu penyesuaian satuan tagihan')->assertSee('Satuan tagihan')->assertSee('Jumlah tagihan')->assertSee('Konfirmasi');
        $this->assertSame(1, substr_count($response->getContent(), 'data-rme-material-row'));
        $this->assertDatabaseMissing('detail_transaksis', ['rme_layanan_material_id' => $this->material->id]);
    }

    public function test_selecting_existing_draft_automatically_reconciles_missing_materials_idempotently(): void
    {
        $parent = $this->trx->detailTransaksis()->sole()->getAttributes();
        $url = route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]);
        $response = $this->get($url)->assertOk();
        $before = $this->detail()->getAttributes();
        $this->get($url)->assertOk();
        $this->assertSame($before, $this->detail()->getAttributes());
        $this->assertSame($parent, DetailTransaksi::find($parent['id_detail'])->getAttributes());
        $this->assertDatabaseCount('transaksi_penjualans', 1);
        $this->assertDatabaseCount('detail_transaksis', 3); // Complete visit includes consultation.
        $this->assertDatabaseHas('detail_transaksis', ['id_transaksi' => $this->trx->id_transaksi, 'id_item' => 'JSA001']);
        $this->assertSame(1, $this->detail()->stock_factor_snapshot);
        $this->assertSame('automatic', $this->detail()->billing_resolution);
        $this->assertSame(1000, $this->item->refresh()->stok);
        foreach (['Sinkronkan material', 'Belum ditagihkan', 'Otomatis', 'Resolusi tagihan material selesai.'] as $text) {
            $response->assertDontSee($text);
        }
        $response->assertSee('Clinical mask');
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_ambiguous_unit_on_page_load_shows_only_exception_controls_and_resolution_becomes_normal(): void
    {
        $this->material->update(['satuan_snapshot' => 'unknown']);
        $url = route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]);
        $this->get($url)->assertOk()->assertSee('Perlu penyesuaian satuan tagihan')->assertSee('Konfirmasi')->assertDontSee('Sinkronkan material');
        $this->assertDatabaseMissing('detail_transaksis', ['rme_layanan_material_id' => $this->material->id]);
        $this->post($this->url(), $this->manualPayload($this->unit->id, 2))->assertRedirect($url);
        $response = $this->get($url)->assertOk()->assertDontSee('Perlu penyesuaian satuan tagihan')->assertDontSee('Resolusi tagihan material selesai.');
        $row = explode('</tr>', explode('data-rme-material-row>', $response->getContent(), 2)[1], 2)[0];
        $this->assertStringNotContainsString('Manual', $row);
        $this->assertStringNotContainsString('Konfirmasi', $row);
        $this->assertSame('manual', $this->detail()->billing_resolution);
    }

    public function test_selecting_finalized_transaction_does_not_reconstruct_missing_materials(): void
    {
        $this->trx->forceFill(['finalized_at' => now()])->save();
        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk();
        $this->assertDatabaseCount('detail_transaksis', 1);
        $this->assertSame(1000, $this->item->refresh()->stok);
    }

    #[DataProvider('genericActions')]
    public function test_generated_material_generic_quantity_and_unit_edits_are_rejected(string $route, array $payload): void
    {
        $this->import();
        $before = $this->detail()->getAttributes();
        $this->post(route($route, [$this->trx->id_transaksi, $this->detail()->id_detail]), $payload)->assertSessionHasErrors('items');
        $this->assertSame($before, $this->detail()->getAttributes());
    }

    public static function genericActions(): array
    {
        return [['kasir.pos.items.qty', ['qty' => 9]], ['kasir.pos.items.unit', ['satuan' => 'PCS']]];
    }

    public function test_removing_generated_material_also_removes_its_billed_parent_only(): void
    {
        $this->import();
        $source = $this->material->fresh()->toArray();
        $parent = $this->trx->detailTransaksis()->where('rme_layanan_id', $this->service->id)->sole();

        $this->post(route('kasir.pos.items.remove', [$this->trx->id_transaksi, $this->detail()->id_detail]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('detail_transaksis', ['id_detail' => $parent->id_detail]);
        $this->assertDatabaseMissing('detail_transaksis', ['rme_layanan_material_id' => $this->material->id]);
        $this->assertEquals($source, $this->material->fresh()->toArray());
    }

    public function test_stale_transaction_import_and_manual_resolution_reject_finalized_cart(): void
    {
        $stale = $this->trx->fresh();
        $this->import();
        app(TransaksiPostingService::class)->finalize($this->trx);
        foreach ([[], [$this->material->id => ['item_unit_id' => $this->unit->id, 'qty' => 9]]] as $manual) {
            try {
                app(RmeMaterialImportService::class)->import($stale, $this->rme->id_rme, $manual);
                $this->fail('Finalized authoritative transaction must reject stale mutation.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('difinalisasi', $e->getMessage());
            }
        }
        $this->postJson($this->url(), $this->manualPayload($this->unit->id, 9))->assertConflict();
        $this->assertSame(998, $this->item->refresh()->stok);
    }

    public function test_material_stock_uses_snapshot_after_master_factor_and_type_changes_and_posts_once(): void
    {
        $this->unit->update(['is_default' => false]);
        $box = $this->unit($this->item, 'BOX', 10, true);
        $this->material->update(['qty' => 2, 'satuan_snapshot' => 'BOX']);
        $this->import();
        $box->update(['factor_to_base' => 12]);
        $this->item->update(['tipe_item' => 'jasa']);
        app(TransaksiPostingService::class)->finalize($this->trx);
        app(TransaksiPostingService::class)->finalize($this->trx->fresh());
        $this->assertSame(980, $this->item->refresh()->stok);
        $this->assertSame(0, Item::findOrFail('JSA-NEB')->stok);
        $this->assertSame(10, $this->detail()->stock_factor_snapshot);
    }

    public function test_incomplete_material_resolution_blocks_finalization_and_cash_without_stock_or_payment_effects(): void
    {
        $this->material->update(['qty' => '0.500']);
        $this->import();
        foreach (['finalize', 'cash'] as $action) {
            try {
                $action === 'cash' ? app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi)) : app(TransaksiPostingService::class)->finalize($this->trx);
                $this->fail('Unresolved materials must not finalize or pay.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('belum lengkap', $e->getMessage());
            }
        }
        $this->assertNull($this->trx->refresh()->finalized_at);
        $this->assertSame(1000, $this->item->refresh()->stok);
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_cash_discount_accounting_preserves_material_classification_after_master_change(): void
    {
        $this->import();
        $this->trx->update(['diskon' => 10]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->item->update(['tipe_item' => 'obat', 'kode_akun_pendapatan' => '411']);
        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        app(PaymentService::class)->payCash($this->trx->id_transaksi, $this->cashTenderFor($this->trx->id_transaksi));
        $journal = JurnalEntry::where('ref_id', $payment->id_pembayaran)->get();
        $this->assertEquals(2000, $journal->where('kode_akun', '417')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertEquals(30000, $journal->where('kode_akun', '413')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertEquals(3200, $journal->where('kode_akun', '414')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertEquals(28800, $journal->where('kode_akun', '111')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertEquals(0, $journal->where('kode_akun', '212')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertEquals($journal->where('posisi_dr_cr', 'D')->sum('nominal'), $journal->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertDatabaseCount('pembayarans', 1);
        $this->assertSame(998, $this->item->refresh()->stok);
    }

    public function test_wrong_patient_rme_and_foreign_material_choice_are_rejected(): void
    {
        Pasien::create(['id_pasien' => 'OTHER', 'no_rm' => 'OTHER', 'nama_pasien' => 'Other', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $this->trx->update(['id_pasien' => 'OTHER']);
        $this->postJson($this->url(), ['id_rme' => $this->rme->id_rme])->assertUnprocessable();
        $this->trx->update(['id_pasien' => 'PS-M2']);
        $this->postJson($this->url(), ['id_rme' => $this->rme->id_rme, 'manual' => [999999 => ['item_unit_id' => $this->unit->id, 'qty' => 1]]])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 1);
    }

    public function test_same_material_cannot_be_imported_into_another_transaction(): void
    {
        $this->import();
        $second = $this->transaction('TRX-M2-B');
        $this->parentDetail($second);
        try {
            app(RmeMaterialImportService::class)->import($second, $this->rme->id_rme);
            $this->fail('Duplicate clinical import accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('transaksi lain', $exception->getMessage());
        }
        $this->assertSame(1, DetailTransaksi::where('rme_layanan_material_id', $this->material->id)->count());
    }

    public function test_ordinary_stock_rows_retain_master_lookup_behavior(): void
    {
        $this->import();
        $this->line(['qty' => 3, 'subtotal' => 3000]);
        $this->unit->update(['factor_to_base' => 2]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(992, $this->item->refresh()->stok); // material 2×1, ordinary 3×2
    }

    public function test_whole_proven_conversion_to_default_selling_unit_is_exact(): void
    {
        $this->unit->update(['is_default' => false]);
        $this->unit($this->item, 'BOX', 10, true);
        $this->item->update(['harga_default' => 10000]);
        $this->material->update(['qty' => 20]);
        $this->import();
        $this->assertSame(2, $this->detail()->qty);
        $this->assertSame('box', $this->detail()->satuan_snapshot);
        $this->assertSame(10, $this->detail()->stock_factor_snapshot);
        $this->assertSame(20000, $this->detail()->subtotal);
    }

    public function test_material_never_merges_with_parent_service_even_if_item_identity_matches(): void
    {
        $this->service->update(['id_item' => $this->item->id_item]);
        $parent = $this->trx->detailTransaksis()->where('rme_layanan_id', $this->service->id)->sole();
        $parent->update(['id_item' => $this->item->id_item]);
        $this->import();
        $this->post(route('kasir.pos.items.add', $this->trx), ['id_item' => $this->item->id_item])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->trx->detailTransaksis()->where('id_item', $this->item->id_item)->count());
        $this->assertSame(3, $parent->refresh()->qty);
        $this->assertSame(2, $this->detail()->qty);
    }

    #[DataProvider('unsupportedMasterCases')]
    public function test_unsupported_material_master_fails_without_partial_import(array $changes): void
    {
        $this->item->update($changes);
        $this->postJson($this->url(), ['id_rme' => $this->rme->id_rme])->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 1);
        $this->assertNull($this->trx->refresh()->finalized_at);
    }

    public static function unsupportedMasterCases(): array
    {
        return [[['tipe_item' => 'obat']], [['tipe_item' => 'jasa']], [['is_active' => false]], [['stok' => 1]]];
    }

    public function test_missing_unit_metadata_requires_resolution_instead_of_factor_one_fallback(): void
    {
        $this->unit->delete();
        $this->assertFalse($this->import()['resolved']);
        $this->postJson($this->url(), $this->manualPayload($this->unit->id, 1))->assertUnprocessable();
        $this->assertDatabaseCount('detail_transaksis', 1);
    }

    #[DataProvider('invalidPersistedDetails')]
    public function test_finalization_rejects_invalid_material_details_atomically(array $changes): void
    {
        $this->import();
        $this->detail()->update($changes);
        try {
            app(TransaksiPostingService::class)->finalize($this->trx);
            $this->fail('Invalid material must not finalize.');
        } catch (RuntimeException) {
            $this->assertNull($this->trx->refresh()->finalized_at);
            $this->assertSame(1000, $this->item->refresh()->stok);
        }
    }

    public static function invalidPersistedDetails(): array
    {
        return [[['stock_factor_snapshot' => null]], [['billing_resolution' => null]], [['satuan_snapshot' => null]],
            [['qty' => 0]], [['source' => 'eresep']], [['item_type_snapshot' => 'jasa']], [['subtotal' => 1]], [['id_item' => 'JSA001']]];
    }

    public function test_finalization_rejects_foreign_material_provenance(): void
    {
        $this->import();
        $foreignRme = Rme::create(['id_rme' => 'RME-FOREIGN', 'id_pasien' => $this->rme->id_pasien,
            'id_dokter' => $this->rme->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
        $service = $foreignRme->layanan()->create(['id_item' => 'JSA-NEB', 'nama_layanan' => 'Other', 'jenis_layanan' => 'tindakan', 'qty' => 1, 'tarif' => 10000]);
        $foreign = $service->materials()->create(['id_item' => $this->item->id_item, 'nama_item_snapshot' => 'Foreign', 'satuan_snapshot' => 'PCS', 'qty' => 1]);
        $this->postJson($this->url(), ['id_rme' => $foreignRme->id_rme])->assertUnprocessable();
        $this->postJson($this->url(), ['id_rme' => $this->rme->id_rme, 'manual' => [$foreign->id => ['item_unit_id' => $this->unit->id, 'qty' => 1]]])->assertUnprocessable();
        $this->line(['rme_layanan_material_id' => $foreign->id, 'stock_factor_snapshot' => 1, 'billing_resolution' => 'automatic', 'item_type_snapshot' => 'lainnya']);
        $this->expectException(RuntimeException::class);
        app(TransaksiPostingService::class)->finalize($this->trx);
    }

    public function test_parent_service_removal_blocks_finalization_without_defining_omission_policy(): void
    {
        $this->import();
        $this->trx->detailTransaksis()->where('rme_layanan_id', $this->service->id)->delete();
        $this->expectException(RuntimeException::class);
        app(TransaksiPostingService::class)->finalize($this->trx);
    }

    public function test_insufficient_stock_at_finalization_rolls_back_and_retry_can_complete(): void
    {
        $this->import();
        $this->item->update(['stok' => 1]);
        try {
            app(TransaksiPostingService::class)->finalize($this->trx);
            $this->fail('Insufficient stock must fail.');
        } catch (RuntimeException) {
            $this->assertNull($this->trx->refresh()->finalized_at);
            $this->assertSame(1, $this->item->refresh()->stok);
        }
        $this->item->update(['stok' => 100]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $this->assertSame(98, $this->item->refresh()->stok);
    }

    public function test_incomplete_material_cannot_initiate_qris(): void
    {
        $this->material->update(['qty' => '0.500']);
        $this->import();
        try {
            app(PaymentService::class)->payQris($this->trx->id_transaksi);
            $this->fail('Incomplete material cannot initiate payment.');
        } catch (RuntimeException) {
            $this->assertNull($this->trx->refresh()->finalized_at);
            $this->assertDatabaseCount('pembayarans', 0);
        }
    }

    public function test_qris_success_and_duplicate_webhook_preserve_material_accounting_and_stock(): void
    {
        $this->import();
        $this->trx->update(['diskon' => 10]);
        app(TransaksiPostingService::class)->finalize($this->trx);
        $payment = Pembayaran::create(['id_pembayaran' => 'PAY-M2', 'id_transaksi' => $this->trx->id_transaksi,
            'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 28800, 'order_id' => 'ORDER-M2']);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $payload = ['order_id' => 'ORDER-M2', 'transaction_status' => 'settlement', 'gross_amount' => '28800', 'transaction_id' => 'MID-M2'];
        app(MidtransWebhookService::class)->handle($payload);
        $count = JurnalEntry::count();
        app(MidtransWebhookService::class)->handle($payload);
        $journal = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertEquals(2000, $journal->where('kode_akun', '417')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertEquals(3200, $journal->where('kode_akun', '414')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertEquals($journal->where('posisi_dr_cr', 'D')->sum('nominal'), $journal->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame($count, JurnalEntry::count());
        $this->assertSame(998, $this->item->refresh()->stok);
        $this->assertSame('paid', $this->trx->refresh()->status_pembayaran);
        $this->assertSame(0, PrescriptionPickupQueue::count());
    }

    private function import(array $manual = []): array
    {
        return app(RmeMaterialImportService::class)->import($this->trx, $this->rme->id_rme, $manual);
    }

    private function manualPayload(int $unit, mixed $qty): array
    {
        return ['id_rme' => $this->rme->id_rme, 'manual' => [$this->material->id => ['item_unit_id' => $unit, 'qty' => $qty]]];
    }

    private function url(): string
    {
        return route('kasir.pos.materials.import', $this->trx->id_transaksi);
    }

    private function detail(): DetailTransaksi
    {
        return $this->trx->detailTransaksis()->where('rme_layanan_material_id', $this->material->id)->sole();
    }

    private function source(): RmeLayananMaterial
    {
        return $this->service->materials()->create(['id_item' => $this->item->id_item, 'nama_item_snapshot' => 'Clinical mask', 'qty' => 2, 'satuan_snapshot' => 'PCS', 'urutan' => 1]);
    }

    private function unit(Item $item, string $code, int $factor, bool $default): ItemUnit
    {
        $unit = Satuan::firstOrCreate(['kode' => $code], ['nama' => $code]);

        return ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => $factor, 'is_default' => $default]);
    }

    private function otherItem(): Item
    {
        return Item::create(['id_item' => 'ITM-OTHER', 'nama_item' => 'Other', 'tipe_item' => 'lainnya', 'satuan' => 'PCS', 'harga_default' => 1000, 'stok' => 100, 'is_active' => true, 'kode_akun_pendapatan' => '417']);
    }

    private function transaction(string $id): TransaksiPenjualan
    {
        return TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => $id, 'id_rme' => $this->rme->id_rme,
            'id_pasien' => $this->rme->id_pasien, 'id_dokter' => $this->rme->id_dokter, 'id_kasir' => 'KS-M2',
            'tgl_transaksi' => today(), 'subtotal' => 30000, 'total' => 30000, 'diskon' => 0, 'status_pembayaran' => 'unpaid']);
    }

    private function parentDetail(TransaksiPenjualan $trx): DetailTransaksi
    {
        return DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'JSA-NEB', 'rme_layanan_id' => $this->service->id,
            'nama_item_snapshot' => 'NEBULIZER', 'satuan_snapshot' => 'layanan', 'qty' => 3, 'harga_satuan' => 10000, 'subtotal' => 30000, 'kode_akun_pendapatan' => '413', 'source' => 'manual']);
    }

    private function line(array $attributes = []): DetailTransaksi
    {
        return DetailTransaksi::create(array_merge(['id_transaksi' => $this->trx->id_transaksi, 'id_item' => $this->item->id_item,
            'nama_item_snapshot' => 'Other provenance', 'satuan_snapshot' => 'pcs', 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => '417', 'source' => 'manual'], $attributes));
    }
}
