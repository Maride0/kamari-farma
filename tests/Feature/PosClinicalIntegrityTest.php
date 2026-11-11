<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Item;
use App\Models\JurnalEntry;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Services\ClinicalSaleClaimService;
use App\Services\Kasir\PosCartService;
use App\Services\PaymentService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PosClinicalIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private TransaksiPenjualan $trx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $cashier = Kasir::firstOrFail();
        $this->actingAs($cashier->user);
        $this->trx = TransaksiPenjualan::create([
            'id_transaksi' => 'R2-T', 'no_transaksi' => 'R2-T', 'id_kasir' => $cashier->id_kasir,
            'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid', 'subtotal' => 0, 'total' => 0,
        ]);
    }

    public function test_manual_picker_filters_before_pagination_and_search(): void
    {
        Item::findOrFail('OBT001')->update(['is_active' => false]);
        Item::create(['id_item' => 'CUSTOM-SERVICE', 'nama_item' => 'Custom clinical service',
            'tipe_item' => 'jasa', 'kode_akun_pendapatan' => '413', 'is_active' => true]);
        Item::create(['id_item' => 'JSA-LEGACY', 'nama_item' => 'Legacy service',
            'tipe_item' => 'lainnya', 'kode_akun_pendapatan' => '412', 'is_active' => true]);
        $ids = [];
        $page = 1;
        do {
            $data = $this->getJson(route('kasir.pos.items.search', ['page' => $page]))->assertOk()->json();
            $ids = [...$ids, ...array_column($data['items'], 'id_item')];
            $page = $data['next_page'];
        } while ($page !== null);
        $this->assertContains('OBT039', $ids);
        foreach (['ITM001', 'ITM002', 'ITM003', 'ITM004', 'ITM005'] as $id) {
            $this->assertContains($id, $ids);
        }
        foreach (['JSA001', 'JSA002', 'JSA003', 'JSA004', 'JSA008', 'JSA009', 'JSA010', 'CUSTOM-SERVICE', 'JSA-LEGACY', 'OBT001'] as $id) {
            $this->assertNotContains($id, $ids);
        }
        foreach (['JSA005', 'JSA006', 'JSA007'] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->getJson(route('kasir.pos.items.search', ['q' => 'LAB: CEK']))->assertOk()
            ->assertJsonCount(3, 'items');
        $this->assertCount(count(array_unique($ids)), $ids);
    }

    #[DataProvider('clinicalServices')]
    public function test_manual_clinical_add_is_rejected_with_or_without_visit(string $itemId, bool $clinical): void
    {
        if ($clinical) {
            [$rme] = $this->visit();
            $this->select($rme)->assertSessionHasNoErrors();
        }
        $before = $this->snapshot();
        $response = $this->postJson(route('kasir.pos.items.add', $this->trx), ['id_item' => $itemId]);
        $response->assertUnprocessable();
        $this->assertNotEmpty($response->json('message'));
        $this->assertStringNotContainsString('Exception', $response->json('message'));
        $this->assertSame($before, $this->snapshot());
    }

    public static function clinicalServices(): array
    {
        $cases = [];
        foreach (['JSA001', 'JSA002', 'JSA003', 'JSA004', 'JSA008', 'JSA009', 'JSA010'] as $id) {
            foreach ([false, true] as $clinical) {
                $cases[] = [$id, $clinical];
            }
        }

        return $cases;
    }

    public function test_manual_laboratory_services_post_to_413_without_rme_or_doctor_honor(): void
    {
        foreach (['JSA005', 'JSA006', 'JSA007'] as $id) {
            $this->post(route('kasir.pos.items.add', $this->trx), ['id_item' => $id])->assertSessionHasNoErrors();
        }

        $this->assertNull($this->trx->fresh()->id_rme);
        $this->assertNull($this->trx->fresh()->id_dokter);
        $this->assertNull($this->trx->fresh()->id_eresep);
        $this->assertSame(0, DB::table('rmes')->count());
        $this->assertSame(0, DB::table('e_reseps')->count());

        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, 1000000);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();

        $this->assertSame(80000, (int) $entries->where('kode_akun', '413')->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertFalse($entries->contains(fn ($entry) => $entry->kode_akun === '212'));
        $this->assertFalse($entries->contains(fn ($entry) => $entry->kode_akun === '412' && $entry->posisi_dr_cr === 'K'));
    }

    public function test_inactive_manual_laboratory_service_is_rejected_even_with_flag_enabled(): void
    {
        Item::findOrFail('JSA005')->update(['is_active' => false, 'manual_pos_allowed' => true]);

        $this->postJson(route('kasir.pos.items.add', $this->trx), ['id_item' => 'JSA005'])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('detail_transaksis', ['id_transaksi' => $this->trx->id_transaksi, 'id_item' => 'JSA005']);
    }

    public function test_seeded_manual_service_flags_are_default_off_except_the_three_approved_labs(): void
    {
        foreach (['JSA005', 'JSA006', 'JSA007'] as $id) {
            $this->assertTrue(Item::findOrFail($id)->manual_pos_allowed);
        }
        foreach (['JSA001', 'JSA002', 'JSA003', 'JSA004', 'JSA008', 'JSA009', 'JSA010'] as $id) {
            $this->assertFalse(Item::findOrFail($id)->manual_pos_allowed);
        }

        $custom = app(\App\Services\Kasir\ItemService::class)->create([
            'nama_item' => 'Jasa baru', 'tipe_item' => 'jasa', 'harga_default' => 1000,
        ], true, true);
        $this->assertFalse($custom->manual_pos_allowed);

        $admin = \App\Models\User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin)->get(route('admin.items.edit', 'JSA005'))->assertOk()
            ->assertSee('Boleh dijual langsung di POS tanpa RME');
        foreach (['JSA001', 'JSA010'] as $id) {
            $this->get(route('admin.items.edit', $id))->assertOk()
                ->assertSee('tidak tersedia untuk konsultasi atau Jasa Racik');
        }
    }

    public function test_pos_does_not_render_the_unfinished_package_entry_point(): void
    {
        $html = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->getContent();
        $this->assertStringNotContainsString('Paket barang', $html);
        $this->assertStringContainsString('Cari', $html);
    }

    public function test_master_backend_rejects_enabling_consultation_or_racikan_for_manual_pos(): void
    {
        foreach (['JSA001', 'JSA010'] as $id) {
            try {
                app(\App\Services\Kasir\ItemService::class)->update(Item::findOrFail($id), [
                    'tipe_item' => 'jasa', 'manual_pos_allowed' => true,
                ], true);
                $this->fail('Protected service should reject manual POS eligibility.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertArrayHasKey('manual_pos_allowed', $exception->errors());
            }
            $this->assertFalse(Item::findOrFail($id)->manual_pos_allowed);
        }
    }

    public function test_retail_goods_can_be_added_edited_and_removed_without_rme(): void
    {
        foreach (['OBT039', 'ITM001', 'ITM005'] as $id) {
            $this->post(route('kasir.pos.items.add', $this->trx), ['id_item' => $id])->assertSessionHasNoErrors();
            $row = $this->trx->detailTransaksis()->where('id_item', $id)->sole();
            $this->post(route('kasir.pos.items.qty', [$this->trx, $row->id_detail]), ['qty' => 2])->assertSessionHasNoErrors();
            $this->assertSame(2, $row->fresh()->qty);
            $this->post(route('kasir.pos.items.remove', [$this->trx, $row->id_detail]))->assertSessionHasNoErrors();
            $this->assertNull($row->fresh());
        }
        $this->assertNull($this->trx->fresh()->id_rme);
        $this->assertNull($this->trx->fresh()->id_eresep);
    }

    public function test_only_ordinary_prescription_quantities_are_editable_and_optional_billing_rows_expose_removal(): void
    {
        [$rme, $rx] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        $rows = $this->trx->detailTransaksis()->orderBy('id_detail')->get();
        $this->assertCount(8, $rows);
        $before = $this->snapshot();
        foreach ($rows as $row) {
            $this->assertTrue(app(PosCartService::class)->isClinicalDetail($row));
            foreach (['qty' => ['qty' => 9], 'unit' => ['satuan' => 'box']] as $action => $payload) {
                $this->postJson(route('kasir.pos.items.'.$action, [$this->trx, $row->id_detail]), $payload + [
                    'id_item' => 'OBT001', 'source' => 'manual', 'eresep_item_id' => null, 'rme_layanan_id' => null,
                ])->assertUnprocessable()->assertJsonPath('message', PosCartService::CLINICAL_READ_ONLY);
                $this->assertSame($before, $this->snapshot());
            }
        }

        $consultation = $rows->firstWhere('id_item', 'JSA001');
        $prescription = $rows->firstWhere('eresep_item_id', '!=', null);
        $treatment = $rows->firstWhere('id_item', 'JSA002');
        $this->postJson(route('kasir.pos.items.remove', [$this->trx, $consultation->id_detail]))
            ->assertUnprocessable()->assertJsonPath('message', PosCartService::CONSULTATION_REQUIRED);

        $html = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->getContent();
        foreach ($rows as $row) {
            foreach (['qty', 'unit'] as $action) {
                $url = route('kasir.pos.items.'.$action, [$this->trx, $row->id_detail]);
                if ($action === 'qty' && app(\App\Services\Kasir\PrescriptionBillingQuantityService::class)->canAdjust($row->fresh(), $this->trx->fresh())) {
                    $this->assertStringContainsString($url, $html);
                } else {
                    $this->assertStringNotContainsString($url, $html);
                }
            }
        }
        $this->assertStringNotContainsString(route('kasir.pos.items.remove', [$this->trx, $consultation->id_detail]), $html);
        $this->assertStringContainsString(route('kasir.pos.items.remove', [$this->trx, $prescription->id_detail]), $html);
        $this->assertStringContainsString(route('kasir.pos.items.remove', [$this->trx, $treatment->id_detail]), $html);
        $this->assertStringContainsString(route('kasir.pos.racikan.remove', [$this->trx, 'R2-G']), $html);
        $this->assertSame($rx->id_eresep, $this->trx->fresh()->id_eresep);
        $this->assertSame($this->trx->id_transaksi, app(ClinicalSaleClaimService::class)->owner($rme->id_rme, $rx->id_eresep)->id_transaksi);
    }

    public function test_optional_clinical_billing_rows_can_be_removed_without_mutating_sources_or_reimporting(): void
    {
        [$rme, $rx] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        $sourceItem = $rx->items()->sole()->toArray();
        $sourceRacikan = $rx->racikans()->with('ingredients')->sole()->toArray();
        $sourceServices = $rme->layanan()->with('materials')->orderBy('id')->get()->toArray();

        $this->post(route('kasir.pos.items.add', $this->trx), ['id_item' => 'ITM001'])->assertSessionHasNoErrors();
        $manualMaterial = $this->trx->detailTransaksis()->where('id_item', 'ITM001')->whereNull('rme_layanan_material_id')->sole();
        $prescription = $this->trx->detailTransaksis()->whereNotNull('eresep_item_id')->sole();
        $treatment = $this->trx->detailTransaksis()->where('id_item', 'JSA002')->sole();
        $lab = $this->trx->detailTransaksis()->where('id_item', 'JSA005')->sole();

        $this->postJson(route('kasir.pos.items.remove', [$this->trx, $prescription->id_detail]))->assertRedirect();
        $this->postJson(route('kasir.pos.items.remove', [$this->trx, $treatment->id_detail]))->assertRedirect();
        $this->assertDatabaseMissing('detail_transaksis', ['id_detail' => $prescription->id_detail]);
        $this->assertDatabaseMissing('detail_transaksis', ['id_detail' => $treatment->id_detail]);
        $this->assertSame(0, $this->trx->detailTransaksis()->whereNotNull('rme_layanan_material_id')->count());
        $this->assertDatabaseHas('detail_transaksis', ['id_detail' => $manualMaterial->id_detail]);

        $this->post(route('kasir.pos.items.remove', [$this->trx, $lab->id_detail]))->assertSessionHasNoErrors();
        $this->postJson(route('kasir.pos.racikan.remove', [$this->trx, 'R2-G']))->assertOk();
        $this->assertSame(0, $this->trx->detailTransaksis()->whereNotNull('racikan_component_type')->count());
        $this->assertTrue($this->trx->racikanPosGroups()->where('e_resep_racikan_id', 'R2-G')->sole()->is_removed);

        $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk();
        $this->select($rme)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->trx->detailTransaksis()->count()); // consultation + unrelated manual material
        $this->assertSame($sourceItem, $rx->items()->sole()->toArray());
        $this->assertSame($sourceRacikan, $rx->racikans()->with('ingredients')->sole()->toArray());
        $this->assertSame($sourceServices, $rme->layanan()->with('materials')->orderBy('id')->get()->toArray());

        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, 1000000);
        $this->assertSame('paid_by_customer', $payment->status_pembayaran);
    }

    public function test_consultation_linked_as_an_rme_service_cannot_be_excluded(): void
    {
        [$rme] = $this->visit();
        $consultation = Item::findOrFail(PosCartService::CONSULTATION_ITEM_ID);
        $service = $rme->layanan()->create([
            'id_item' => $consultation->id_item,
            'nama_layanan' => $consultation->nama_item,
            'jenis_layanan' => 'konsultasi',
            'qty' => 1,
            'tarif' => $consultation->harga_default,
            'kode_akun_pendapatan_snapshot' => $consultation->kode_akun_pendapatan,
        ]);
        $this->select($rme)->assertSessionHasNoErrors();
        $detail = $this->trx->detailTransaksis()->where('rme_layanan_id', $service->id)->sole();

        $this->postJson(route('kasir.pos.items.remove', [$this->trx, $detail->id_detail]))
            ->assertUnprocessable()->assertJsonPath('message', PosCartService::CONSULTATION_REQUIRED);

        $this->assertDatabaseHas('detail_transaksis', ['id_detail' => $detail->id_detail]);
        $this->assertDatabaseMissing('pos_billing_exclusions', [
            'id_transaksi' => $this->trx->id_transaksi,
            'source_type' => 'rme_layanan',
            'source_id' => (string) $service->id,
        ]);
    }

    public function test_racikan_header_uses_authoritative_component_total_without_changing_subtotal(): void
    {
        [$rme] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        $before = app(PaymentService::class)->calculateTotals($this->trx)['subtotal'];
        $racikanTotal = $this->trx->detailTransaksis()->whereNotNull('racikan_component_type')->sum('subtotal');

        $html = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-racikan-group-total[^>]*>\s*Rp '.preg_quote(number_format($racikanTotal, 0, ',', '.'), '/').'\s*</', $html);
        $this->assertSame($before, app(PaymentService::class)->calculateTotals($this->trx->fresh())['subtotal']);
    }

    public function test_manual_same_item_row_remains_independent_and_cash_payment_succeeds(): void
    {
        [$rme] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        $clinical = $this->trx->detailTransaksis()->orderBy('id_detail')->get()->toArray();
        $this->post(route('kasir.pos.items.add', $this->trx), ['id_item' => 'OBT039', 'source' => 'eresep'])->assertSessionHasNoErrors();
        $manual = $this->trx->detailTransaksis()->where('id_item', 'OBT039')->where('source', 'manual')->sole();
        $this->post(route('kasir.pos.items.qty', [$this->trx, $manual->id_detail]), ['qty' => 2])->assertSessionHasNoErrors();
        $html = $this->get(route('kasir.pos.index', ['trx' => $this->trx->id_transaksi]))->assertOk()->getContent();
        $this->assertStringContainsString(route('kasir.pos.items.remove', [$this->trx, $manual->id_detail]), $html);
        $this->post(route('kasir.pos.items.remove', [$this->trx, $manual->id_detail]))->assertSessionHasNoErrors();
        $this->assertSame($clinical, $this->trx->detailTransaksis()->orderBy('id_detail')->get()->toArray());
        $this->post(route('kasir.pos.transaksi.discount', $this->trx), ['discount_percent' => 10])->assertSessionHasNoErrors();
        $payment = app(PaymentService::class)->payCash($this->trx->id_transaksi, 1000000);
        $this->assertSame('paid_by_customer', $payment->status_pembayaran);
        $entries = JurnalEntry::where('ref_type', 'payment')->where('ref_id', $payment->id_pembayaran)->get();
        $this->assertNotEmpty($entries);
        $this->assertEquals($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(0, $entries->where('kode_akun', '521')->count());
        $this->assertSame(992, Item::findOrFail('OBT039')->stok); // ordinary 3 + racikan 5
    }

    public function test_whole_unprocessed_draft_cancellation_releases_claim_without_changing_clinical_sources(): void
    {
        [$rme, $rx] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        $source = $rx->items()->get()->toArray();
        $prescription = $this->trx->detailTransaksis()->whereNotNull('eresep_item_id')->sole();
        $this->post(route('kasir.pos.items.remove', [$this->trx, $prescription->id_detail]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pos_billing_exclusions', 1);
        $this->deleteJson(route('kasir.pos.transaksi.destroy', $this->trx))->assertOk();
        $this->assertNull($this->trx->fresh());
        $this->assertSame(0, DB::table('detail_transaksis')->where('id_transaksi', 'R2-T')->count());
        $this->assertSame(0, DB::table('racikan_pos_groups')->where('id_transaksi', 'R2-T')->count());
        $this->assertDatabaseCount('pos_billing_exclusions', 0);
        $this->assertNull(app(ClinicalSaleClaimService::class)->owner($rme->id_rme, $rx->id_eresep));
        $this->assertSame($source, $rx->items()->get()->toArray());
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $rme->id_rme])->assertSessionHasNoErrors();
        $this->assertSame(8, TransaksiPenjualan::where('id_rme', $rme->id_rme)->sole()->detailTransaksis()->count());
    }

    public function test_legacy_prescription_remove_service_only_removes_the_billing_copy(): void
    {
        [$rme, $rx] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        $row = $this->trx->detailTransaksis()->whereNotNull('eresep_item_id')->sole();
        $source = $rx->items()->sole()->toArray();
        app(PosCartService::class)->removeEresepDetail($this->trx, $row->id_detail);
        $this->assertNull($row->fresh());
        $this->assertSame($source, $rx->items()->sole()->toArray());
    }

    public function test_new_service_snapshots_use_jasa_and_reimport_preserves_legacy_snapshots(): void
    {
        [$rme] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        foreach (['JSA001', 'JSA002', 'JSA005', 'JSA010'] as $id) {
            $this->assertSame('jasa', $this->trx->detailTransaksis()->where('id_item', $id)->sole()->satuan_snapshot);
        }
        $this->assertSame(1, $this->trx->detailTransaksis()->where('racikan_component_type', 'fee')->count());
        $row = $this->trx->detailTransaksis()->where('id_item', 'JSA005')->sole();
        foreach (['layanan', null, '', '   '] as $snapshot) {
            $row->update(['satuan_snapshot' => $snapshot]);
            $before = $row->fresh()->getAttributes();
            $this->select($rme)->assertSessionHasNoErrors();
            $this->assertSame($before, $row->fresh()->getAttributes());
        }
    }

    public function test_invoice_service_units_preserve_snapshots_without_master_fallback(): void
    {
        [$rme] = $this->visit();
        $this->select($rme)->assertSessionHasNoErrors();
        $row = $this->trx->detailTransaksis()->where('id_item', 'JSA005')->sole();
        foreach (['layanan' => 'layanan', 'jasa' => 'jasa', '' => '-', '   ' => '-'] as $snapshot => $expected) {
            $row->update(['satuan_snapshot' => $snapshot]);
            $this->assertInvoiceUnit($row, $expected);
        }
        $row->update(['satuan_snapshot' => null]);
        $this->assertInvoiceUnit($row, '-');
    }

    private function assertInvoiceUnit($row, string $expected): void
    {
        $before = $row->fresh()->getAttributes();
        $html = $this->get(route('kasir.transaksi.invoice', $this->trx->id_transaksi))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $unit = $xpath->query('//table[@class="transaction-table"]/tbody/tr[td[2][contains(., "LAB: CEK GULA DARAH")]]/td[4]')->item(0);
        $this->assertNotNull($unit);
        $this->assertSame($expected, trim($unit->textContent));
        $this->assertSame($before, $row->fresh()->getAttributes());
    }

    private function visit(): array
    {
        $rme = Rme::create(['id_rme' => 'R2-R', 'id_pasien' => Pasien::firstOrFail()->id_pasien,
            'id_dokter' => Dokter::firstOrFail()->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'final']);
        foreach (['JSA002', 'JSA005'] as $id) {
            $item = Item::findOrFail($id);
            $service = $rme->layanan()->create(['id_item' => $id, 'nama_layanan' => $item->nama_item,
                'jenis_layanan' => $id === 'JSA005' ? 'laboratorium' : 'tindakan',
                'qty' => 1, 'tarif' => $item->harga_default, 'kode_akun_pendapatan_snapshot' => $item->kode_akun_pendapatan]);
            if ($id === 'JSA002') {
                $service->materials()->create(['id_item' => 'ITM001', 'nama_item_snapshot' => 'Masker Nebulizer Dewasa',
                    'qty' => 1, 'satuan_snapshot' => 'pcs', 'urutan' => 1]);
            }
        }
        $rx = EResep::create(['id_eresep' => 'R2-E', 'id_rme' => $rme->id_rme, 'id_pasien' => $rme->id_pasien, 'tgl_eresep' => today()]);
        $rx->forceFill(['status_eresep' => 'final', 'source' => 'internal'])->save();
        $rx->items()->create(['id_item' => 'OBT039', 'nama_item_snapshot' => 'Paracetamol', 'qty' => 3, 'satuan_snapshot' => 'tablet']);
        $group = $rx->racikans()->create(['id_racikan' => 'R2-G', 'nama_racikan' => 'Puyer', 'qty_hasil' => 10,
            'satuan_hasil_snapshot' => 'bungkus', 'urutan' => 1]);
        $group->ingredients()->create(['id_item' => 'OBT039', 'nama_item_snapshot' => 'Paracetamol',
            'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'urutan' => 1]);

        return [$rme, $rx];
    }

    private function select(Rme $rme)
    {
        return $this->post(route('kasir.pos.transaksi.create'), [
            'selected_transaksi_id' => $this->trx->id_transaksi, 'id_rme' => $rme->id_rme,
        ]);
    }

    private function snapshot(): string
    {
        return json_encode(array_map(fn ($table) => DB::table($table)->get()->all(), [
            'items', 'transaksi_penjualans', 'detail_transaksis', 'racikan_pos_groups',
            'rmes', 'rme_layanans', 'rme_layanan_materials', 'e_reseps', 'e_resep_items',
            'e_resep_racikans', 'e_resep_racikan_ingredients', 'pembayarans', 'jurnal_entries',
        ]));
    }
}
