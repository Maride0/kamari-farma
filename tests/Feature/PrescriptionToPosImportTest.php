<?php

namespace Tests\Feature;

use App\Http\Controllers\Kasir\KasirPosController;
use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use App\Services\TransaksiPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PrescriptionToPosImportTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_first_import_creates_independent_traceable_rows_for_each_prescription_line(): void
    {
        $fixture = $this->fixtureWithPrescription([2, 3], sameItem: true);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $transaction = TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->firstOrFail();
        $details = DetailTransaksi::where('id_transaksi', $transaction->id_transaksi)
            ->where('source', 'eresep')
            ->orderBy('id_detail')
            ->get();

        $this->assertSame($fixture['eresep']->id_eresep, $transaction->id_eresep);
        $this->assertCount(2, $details);
        $this->assertSame(
            $fixture['prescriptionItems']->pluck('id')->sort()->values()->all(),
            $details->pluck('eresep_item_id')->sort()->values()->all()
        );
        $this->assertSame([2, 3], $details->pluck('qty')->sort()->values()->all());
        $this->assertSame(1, $details->pluck('id_item')->unique()->count());
        $this->assertDatabaseCount('e_resep_items', 2);
    }

    public function test_manual_pos_uses_the_item_default_unit_and_price(): void
    {
        $fixture = $this->fixtureWithPrescription([1]);
        $this->addSalesUnits($fixture['item']);
        $transaction = $this->transaction($fixture);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.add', $transaction->id_transaksi), [
                'id_item' => $fixture['item']->id_item,
            ])
            ->assertRedirect();

        $detail = DetailTransaksi::where('id_transaksi', $transaction->id_transaksi)->sole();
        $this->assertSame('tablet', $detail->satuan_snapshot);
        $this->assertSame((int) $fixture['item']->harga_default, $detail->harga_satuan);
        $this->assertSame(1, $detail->qty);
        $this->assertSame((int) $fixture['item']->harga_default, $detail->subtotal);
    }

    public function test_reselection_preserves_partial_billing_without_changing_prescription(): void
    {
        $fixture = $this->fixtureWithPrescription([5]);
        $this->addSalesUnits($fixture['item']);
        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();
        $originalHeader = $this->prescriptionHeaderSnapshot($fixture['eresep']);
        $originalPrescription = $this->prescriptionSnapshot($fixture['prescriptionItems']->sole());

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.qty', [$transaction->id_transaksi, $detail->id_detail]), ['qty' => 2])
            ->assertRedirect()->assertSessionHasNoErrors();
        $before = $detail->refresh()->getAttributes();

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $detail->refresh();
        $this->assertSame(2, $detail->qty);
        $this->assertSame($before, $detail->getAttributes());
        $this->assertCount(1, $this->prescriptionDetails($transaction));
        $this->assertSame($originalHeader, $this->prescriptionHeaderSnapshot($fixture['eresep']->refresh()));
        $this->assertPrescriptionUnchanged($fixture['prescriptionItems']->sole(), $originalPrescription);
    }

    public function test_cashier_cannot_change_the_single_selling_unit_without_mutating_prescription(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $this->addSalesUnits($fixture['item']);
        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();
        $originalPrescription = $this->prescriptionSnapshot($fixture['prescriptionItems']->sole());

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.unit', [$transaction->id_transaksi, $detail->id_detail]), ['satuan' => 'strip'])
            ->assertRedirect()
            ->assertSessionHasErrors('items');

        $chosenUnit = $detail->refresh()->satuan_snapshot;
        $chosenPrice = $detail->harga_satuan;

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $detail->refresh();
        $this->assertSame('tablet', $chosenUnit);
        $this->assertSame($chosenUnit, $detail->satuan_snapshot);
        $this->assertSame((int) $fixture['item']->harga_default, $chosenPrice);
        $this->assertSame((int) $fixture['item']->harga_default, $detail->harga_satuan);
        $this->assertPrescriptionUnchanged($fixture['prescriptionItems']->sole(), $originalPrescription);
    }

    public function test_doctor_prescription_stores_default_unit_snapshot(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $this->addSalesUnits($fixture['item']);
        $line = $fixture['prescriptionItems']->sole();
        $fixture['eresep']->forceFill(['status_eresep' => 'draft'])->save();
        $fixture['rme']->update(['status_rme' => Rme::STATUS_CLAIMED]);

        app(\App\Services\EResepService::class)->updateDraft(
            $fixture['eresep'],
            $fixture['doctor'],
            [],
            [[
                'id' => $line->id,
                'id_item' => $fixture['item']->id_item,
                'qty' => 2,
                'dosis' => '1x sehari',
                'aturan_pakai' => 'Sesudah makan',
                'catatan_item' => null,
            ]]
        );

        $this->assertSame('tablet', $line->refresh()->satuan_snapshot);
    }

    public function test_import_uses_prescription_unit_snapshot_without_converting_quantity_and_adjusts_current_price_by_factor(): void
    {
        $fixture = $this->fixtureWithPrescription([10]);
        $this->addSalesUnits($fixture['item']);
        $line = $fixture['prescriptionItems']->sole();
        $line->update(['satuan_snapshot' => 'strip']);

        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();

        $this->assertSame(10, $detail->qty);
        $this->assertSame('strip', $detail->satuan_snapshot);
        $this->assertSame(10000, $detail->harga_satuan);
        $this->assertSame('strip', $line->refresh()->satuan_snapshot);
    }

    public function test_legacy_prescription_without_unit_snapshot_uses_safe_item_fallback(): void
    {
        $fixture = $this->fixtureWithPrescription([1]);
        $this->addSalesUnits($fixture['item']);

        $this->actingAs($fixture['doctor']->user)
            ->get(route('dokter.ui.eresep.show', $fixture['eresep']))
            ->assertOk()
            ->assertSee('TABLET');
    }

    public function test_prescription_billing_removal_stays_excluded_on_reselection(): void
    {
        $fixture = $this->fixtureWithPrescription([4]);
        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();
        $originalPrescription = $this->prescriptionSnapshot($fixture['prescriptionItems']->sole());

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.remove', [$transaction->id_transaksi, $detail->id_detail]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('detail_transaksis', ['id_detail' => $detail->id_detail]);
        $this->assertDatabaseHas('pos_billing_exclusions', [
            'id_transaksi' => $transaction->id_transaksi,
            'source_type' => 'eresep_item',
            'source_id' => (string) $fixture['prescriptionItems']->sole()->id,
        ]);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $this->assertCount(0, $this->prescriptionDetails($transaction));
        $this->assertPrescriptionUnchanged($fixture['prescriptionItems']->sole(), $originalPrescription);
    }

    public function test_missing_nonexcluded_prescription_billing_row_self_repairs(): void
    {
        $fixture = $this->fixtureWithPrescription([4]);
        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();
        $detail->delete();

        $this->actingAs($fixture['cashier']->user)
            ->get(route('kasir.pos.index', ['trx' => $transaction->id_transaksi]))
            ->assertOk();

        $restored = $this->prescriptionDetails($transaction)->sole();
        $this->assertNotSame($detail->id_detail, $restored->id_detail);
        $this->assertSame($fixture['prescriptionItems']->sole()->id, $restored->eresep_item_id);
        $this->assertDatabaseMissing('pos_billing_exclusions', [
            'id_transaksi' => $transaction->id_transaksi,
            'source_type' => 'eresep_item',
        ]);
    }

    public function test_existing_transaction_with_prescription_marker_is_left_unchanged(): void
    {
        $fixture = $this->fixtureWithPrescription([6]);
        $prescriptionItem = $fixture['prescriptionItems']->sole();
        $transaction = $this->transaction($fixture, $fixture['eresep']->id_eresep);
        $detail = DetailTransaksi::create([
            'id_transaksi' => $transaction->id_transaksi,
            'id_item' => $fixture['item']->id_item,
            'eresep_item_id' => null,
            'nama_item_snapshot' => 'Legacy snapshot',
            'satuan_snapshot' => 'legacy-unit',
            'qty' => 1,
            'harga_satuan' => 321,
            'subtotal' => 321,
            'kode_akun_pendapatan' => $fixture['item']->kode_akun_pendapatan,
            'source' => 'eresep',
        ]);
        $originalPrescription = $this->prescriptionSnapshot($prescriptionItem);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $detail->refresh();
        $this->assertSame(1, $detail->qty);
        $this->assertSame('legacy-unit', $detail->satuan_snapshot);
        $this->assertSame(321, $detail->harga_satuan);
        $this->assertSame('Legacy snapshot', $detail->nama_item_snapshot);
        $this->assertCount(1, $this->prescriptionDetails($transaction));
        $this->assertPrescriptionUnchanged($prescriptionItem, $originalPrescription);
    }

    public function test_partial_import_failure_rolls_back_all_prescription_details_and_marker_then_can_retry(): void
    {
        $fixture = $this->fixtureWithPrescription([2, 20]);
        $fixture['items']->last()->update(['stok' => 5]);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertSessionHasErrors('transaksi');

        $this->assertFalse(TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->exists());

        $fixture['items']->last()->update(['stok' => 100]);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $transaction = TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->firstOrFail();
        $this->assertSame($fixture['eresep']->id_eresep, $transaction->id_eresep);
        $this->assertCount(2, $this->prescriptionDetails($transaction));

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $this->assertCount(2, $this->prescriptionDetails($transaction));
    }

    public function test_service_attachment_is_atomic_one_time_and_never_mutates_original_prescription(): void
    {
        $fixture = $this->fixtureWithPrescription([2, 3]);
        $transaction = $this->transaction($fixture);
        $service = app(PosCartService::class);
        $originalHeader = $this->prescriptionHeaderSnapshot($fixture['eresep']);
        $original = $fixture['prescriptionItems']
            ->mapWithKeys(fn (EResepItem $item) => [$item->id => $this->prescriptionSnapshot($item)])
            ->all();

        try {
            $service->attachEresep($transaction, $fixture['eresep']->id_eresep, [
                $fixture['prescriptionItems']->first()->id,
                999999,
            ]);
            $this->fail('Incomplete prescription selection should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Sebagian item e-Resep tidak ditemukan.', $exception->getMessage());
        }

        $this->assertNull($transaction->refresh()->id_eresep);
        $this->assertCount(0, $this->prescriptionDetails($transaction));

        $added = $service->attachEresep(
            $transaction,
            $fixture['eresep']->id_eresep,
            $fixture['prescriptionItems']->pluck('id')->all()
        );
        $this->assertSame(2, $added);
        $this->assertSame($fixture['eresep']->id_eresep, $transaction->refresh()->id_eresep);
        $this->assertCount(2, $this->prescriptionDetails($transaction));

        $this->assertSame(0, $service->attachEresep(
            $transaction,
            $fixture['eresep']->id_eresep,
            $fixture['prescriptionItems']->pluck('id')->all()
        ));
        $this->assertCount(2, $this->prescriptionDetails($transaction));

        foreach ($fixture['prescriptionItems'] as $prescriptionItem) {
            $this->assertPrescriptionUnchanged($prescriptionItem, $original[$prescriptionItem->id]);
        }
        $this->assertSame($originalHeader, $this->prescriptionHeaderSnapshot($fixture['eresep']->refresh()));
    }

    // These legacy controller actions have no production routes. Exercise them without exposing new endpoints.
    private function registerAttachmentRoutes(): void
    {
        Route::middleware(['web', 'auth', 'role:kasir'])->group(function () {
            Route::post('/phase1/rme/{id_transaksi}', [KasirPosController::class, 'attachRme'])->name('phase1.rme');
            Route::post('/phase1/prescription/{id_transaksi}', [KasirPosController::class, 'attachEresep'])->name('phase1.prescription');
        });
        Route::getRoutes()->refreshNameLookups();
    }

    public static function conflictingAttachments(): array
    {
        $cases = [];
        foreach (['selected', 'rme', 'prescription'] as $path) {
            foreach (['id_dokter', 'id_pasien', 'id_rme'] as $field) {
                $cases[$path.' '.$field] = [$path, $field];
            }
        }

        return $cases;
    }

    #[DataProvider('conflictingAttachments')]
    public function test_attachment_rejects_conflicts_without_changing_identity_or_cart(string $path, string $field): void
    {
        $this->registerAttachmentRoutes();
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture);
        $otherRme = Rme::create([
            'id_rme' => 'OTHER-RME', 'id_pasien' => $fixture['patient']->id_pasien,
            'id_dokter' => $fixture['doctor']->id_dokter, 'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => 'final',
        ]);
        $value = match ($field) {
            'id_dokter' => $this->doctor()->id_dokter,
            'id_pasien' => $this->patient()->id_pasien,
            'id_rme' => $otherRme->id_rme,
        };
        $transaction->update(['id_rme' => null, $field => $value]);
        DetailTransaksi::create([
            'id_transaksi' => $transaction->id_transaksi, 'id_item' => $fixture['item']->id_item,
            'nama_item_snapshot' => 'Existing cart item', 'qty' => 1, 'harga_satuan' => 123,
            'subtotal' => 123, 'kode_akun_pendapatan' => 'REV-DRUG', 'source' => 'manual',
        ]);
        $before = $transaction->refresh()->getAttributes();
        $cart = DetailTransaksi::all()->toArray();
        $this->actingAs($fixture['cashier']->user);
        if ($path === 'selected') {
            $this->post(route('kasir.pos.transaksi.create'), [
                'id_rme' => $fixture['rme']->id_rme, 'selected_transaksi_id' => $transaction->id_transaksi,
            ])->assertSessionHasErrors('transaksi');
        } elseif ($path === 'rme') {
            $this->postJson(route('phase1.rme', $transaction->id_transaksi), [
                'id_rme' => $fixture['rme']->id_rme,
            ])->assertStatus(409);
        } else {
            $this->postJson(route('phase1.prescription', $transaction->id_transaksi), [
                'id_eresep' => $fixture['eresep']->id_eresep,
                'selected_item_ids' => $fixture['prescriptionItems']->pluck('id')->all(),
            ])->assertStatus(422);
        }
        $this->assertSame($before, $transaction->refresh()->getAttributes());
        $this->assertSame($cart, DetailTransaksi::all()->toArray());
        $this->assertSame($fixture['doctor']->id_dokter, $fixture['rme']->refresh()->id_dokter);
    }

    public static function attachmentPaths(): array
    {
        return [['selected'], ['rme'], ['prescription']];
    }

    #[DataProvider('attachmentPaths')]
    public function test_empty_transaction_inherits_authoritative_visit_identity(string $path): void
    {
        $this->registerAttachmentRoutes();
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture);
        $transaction->update(['id_rme' => null, 'id_dokter' => null, 'id_pasien' => null]);
        $this->actingAs($fixture['cashier']->user);
        if ($path === 'selected') {
            $this->post(route('kasir.pos.transaksi.create'), [
                'id_rme' => $fixture['rme']->id_rme, 'selected_transaksi_id' => $transaction->id_transaksi,
            ])->assertSessionHasNoErrors();
        } elseif ($path === 'rme') {
            $this->postJson(route('phase1.rme', $transaction->id_transaksi), [
                'id_rme' => $fixture['rme']->id_rme,
            ])->assertOk();
        } else {
            $this->postJson(route('phase1.prescription', $transaction->id_transaksi), [
                'id_eresep' => $fixture['eresep']->id_eresep,
                'selected_item_ids' => $fixture['prescriptionItems']->pluck('id')->all(),
            ])->assertOk();
        }
        $this->assertSame($fixture['rme']->only(['id_rme', 'id_pasien', 'id_dokter']),
            $transaction->refresh()->only(['id_rme', 'id_pasien', 'id_dokter']));
    }

    public function test_failed_prescription_import_rolls_back_inherited_identity_and_cart(): void
    {
        $fixture = $this->fixtureWithPrescription([2, 200]);
        $transaction = $this->transaction($fixture);
        $transaction->update(['id_rme' => null, 'id_dokter' => null, 'id_pasien' => null]);
        $before = $transaction->refresh()->getAttributes();
        try {
            app(PosCartService::class)->attachEresep($transaction, $fixture['eresep']->id_eresep,
                $fixture['prescriptionItems']->pluck('id')->all());
            $this->fail('Insufficient stock must roll back the entire attachment.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Stok tidak cukup', $exception->getMessage());
        }
        $this->assertSame($before, $transaction->refresh()->getAttributes());
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_existing_internal_prescription_helper_persists_inherited_identity(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture, $fixture['eresep']->id_eresep);
        $transaction->update(['id_pasien' => null, 'id_dokter' => null, 'id_rme' => null]);

        $prescription = app(PosCartService::class)->ensureEresepDraft($transaction);

        $this->assertSame($fixture['eresep']->id_eresep, $prescription->id_eresep);
        $this->assertSame($fixture['rme']->only(['id_pasien', 'id_dokter', 'id_rme']),
            $transaction->refresh()->only(['id_pasien', 'id_dokter', 'id_rme']));
        $this->assertSame('final', $prescription->status_eresep);
        $this->assertDatabaseCount('e_reseps', 1);
    }

    public function test_existing_prescription_helper_rejects_conflicting_identity_atomically(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture, $fixture['eresep']->id_eresep);
        $transaction->update(['id_pasien' => null, 'id_rme' => null, 'id_dokter' => $this->doctor()->id_dokter]);
        $before = $transaction->refresh()->getAttributes();
        try {
            app(PosCartService::class)->ensureEresepDraft($transaction);
            $this->fail('Conflicting doctor must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Dokter transaksi berbeda', $exception->getMessage());
        }
        $this->assertSame($before, $transaction->refresh()->getAttributes());
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_failed_item_addition_rolls_back_existing_prescription_identity_inheritance(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture, $fixture['eresep']->id_eresep);
        $transaction->update(['id_pasien' => null, 'id_dokter' => null, 'id_rme' => null]);
        $before = $transaction->refresh()->getAttributes();
        try {
            app(PosCartService::class)->addEresepItem($transaction, $fixture['item']->id_item);
            $this->fail('Final prescriptions cannot be edited.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('e-Resep sudah final', $exception->getMessage());
        }
        $this->assertSame($before, $transaction->refresh()->getAttributes());
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_consistent_rme_transfer_and_finalization_succeeds(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->selectRme($fixture);
        foreach (['111' => 'Kas / Bank', '411' => 'Penjualan Obat',
            '412' => 'Pendapatan Jasa Konsultasi', '213' => 'PPN Keluaran',
            '212' => 'Utang Jasa Dokter', '511' => 'Beban Komisi Dokter',
            '414' => 'Potongan Penjualan'] as $code => $name) {
            Coa::create(['kode_akun' => $code, 'nama_akun' => $name]);
        }
        $result = app(TransaksiPostingService::class)->finalize($transaction);
        $this->assertSame('unpaid', $result->status_pembayaran);
        $this->assertTrue(app(PosCartService::class)->isLocked($result));
        $this->assertDatabaseMissing('jurnal_entries', ['ref_id' => $result->id_transaksi]);
        $this->assertSame(98, $fixture['item']->refresh()->stok);
        $this->assertSame($fixture['doctor']->id_dokter, $result->id_dokter);
        $this->assertSame($fixture['rme']->id_rme, $result->id_rme);
        $this->assertSame($fixture['eresep']->id_eresep, $result->id_eresep);
    }

    public static function invalidFinalizationIdentity(): array
    {
        return [['id_pasien', false], ['id_dokter', false], ['id_rme', false],
            ['id_pasien', true], ['id_dokter', true], ['id_eresep', true]];
    }

    #[DataProvider('invalidFinalizationIdentity')]
    public function test_finalization_rejects_missing_or_contradictory_identity_without_side_effects(string $field, bool $conflict): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->selectRme($fixture);
        $value = null;
        if ($conflict) {
            $value = match ($field) {
                'id_pasien' => $this->patient()->id_pasien,
                'id_dokter' => $this->doctor()->id_dokter,
                'id_eresep' => $this->otherPrescription($fixture)->id_eresep,
            };
        }
        $transaction->update([$field => $value]);
        $before = $transaction->refresh()->getAttributes();
        $stock = $fixture['item']->refresh()->stok;
        try {
            app(TransaksiPostingService::class)->finalize($transaction);
            $this->fail('Invalid identity must not finalize.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertSame($before, $transaction->refresh()->getAttributes());
        $this->assertSame($stock, $fixture['item']->refresh()->stok);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }

    public function test_finalization_endpoint_returns_validation_error_for_service_without_visit(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->selectRme($fixture);
        $transaction->update(['id_rme' => null]);
        $this->actingAs($fixture['cashier']->user)
            ->postJson(route('kasir.transaksi.finalize', $transaction->id_transaksi))
            ->assertStatus(422)->assertJsonPath('message',
                'Transaksi layanan klinis harus memiliki pasien dan dokter yang merawat serta RME yang sesuai.');
        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'revenue', 'ref_id' => $transaction->id_transaksi]);
    }

    public function test_existing_internal_prescription_blocks_a_different_rme_before_cart_sync(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $other = $this->otherPrescription($fixture);
        $transaction = $this->transaction($fixture, $other->id_eresep);
        $transaction->update(['id_rme' => null, 'id_dokter' => null, 'id_pasien' => null]);
        $before = $transaction->refresh()->getAttributes();
        $this->actingAs($fixture['cashier']->user)->post(route('kasir.pos.transaksi.create'), [
            'id_rme' => $fixture['rme']->id_rme, 'selected_transaksi_id' => $transaction->id_transaksi,
        ])->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $transaction->refresh()->getAttributes());
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_internal_prescription_header_patient_must_match_its_rme(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture);
        $fixture['eresep']->update(['id_pasien' => $this->patient()->id_pasien]);
        $before = $transaction->refresh()->getAttributes();
        try {
            app(PosCartService::class)->attachEresep($transaction, $fixture['eresep']->id_eresep,
                $fixture['prescriptionItems']->pluck('id')->all());
            $this->fail('Contradictory prescription patient must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Pasien resep', $exception->getMessage());
        }
        $this->assertSame($before, $transaction->refresh()->getAttributes());
        $this->assertDatabaseCount('detail_transaksis', 0);
    }

    public function test_orphan_internal_prescription_does_not_assign_transaction_identity(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture);
        $fixture['eresep']->update(['id_rme' => null]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('e-Resep internal harus memiliki RME.');
        app(PosCartService::class)->attachEresep($transaction, $fixture['eresep']->id_eresep,
            $fixture['prescriptionItems']->pluck('id')->all());
    }

    private function otherPrescription(array $fixture): EResep
    {
        $rme = Rme::create([
            'id_rme' => 'OTHER-RME', 'id_pasien' => $fixture['patient']->id_pasien,
            'id_dokter' => $this->doctor()->id_dokter, 'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => 'final',
        ]);

        return EResep::create(['id_eresep' => 'OTHER-RX', 'id_rme' => $rme->id_rme]);
    }

    public function test_identity_endpoint_cannot_replace_existing_doctor_or_patient(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture);
        $transaction->update(['id_rme' => null]);
        $before = $transaction->refresh()->getAttributes();
        $this->actingAs($fixture['cashier']->user)->post(route('kasir.pos.transaksi.identity', $transaction->id_transaksi), [
            'id_pasien' => $this->patient()->id_pasien, 'id_dokter' => $this->doctor()->id_dokter,
        ])->assertSessionHasErrors('transaksi');
        $this->assertSame($before, $transaction->refresh()->getAttributes());
    }

    public function test_external_prescription_text_never_assigns_a_structured_doctor(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $transaction = $this->transaction($fixture);
        $transaction->update(['id_rme' => null, 'id_dokter' => null, 'id_pasien' => null]);
        $fixture['eresep']->forceFill(['id_rme' => null, 'source' => 'external',
            'external_doctor_name' => $fixture['doctor']->user->name])->save();
        app(PosCartService::class)->attachEresep($transaction, $fixture['eresep']->id_eresep,
            $fixture['prescriptionItems']->pluck('id')->all());
        $this->assertNull($transaction->refresh()->id_dokter);
        $this->assertNull($transaction->id_rme);
        app(PosCartService::class)->ensureEresepDraft($transaction);
        $this->assertNull($transaction->refresh()->id_dokter);
        $this->assertNull($transaction->id_rme);
    }

    private function fixtureWithPrescription(array $quantities, bool $sameItem = false): array
    {
        $this->account('REV-DRUG');
        $this->account('REV-SERVICE');
        $this->item('JSA001', 'Jasa Pemeriksaan', 'jasa', 100000, 999, 'REV-SERVICE');

        $cashier = $this->cashier();
        $doctor = $this->doctor();
        $patient = $this->patient();
        $rme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(),
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'keluhan' => 'Keluhan pasien',
            'diagnosis_text' => 'Diagnosis dokter',
            'status_rme' => Rme::STATUS_FINAL,
        ]);
        $eresep = new EResep([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $patient->id_pasien,
            'tgl_eresep' => now()->toDateString(),
        ]);
        $eresep->status_eresep = 'final';
        $eresep->source = 'internal';
        $eresep->save();

        $sharedItem = $sameItem
            ? $this->item('DRUG-'.$this->nextId(), 'Obat bersama', 'obat', 1000, 100, 'REV-DRUG')
            : null;
        $items = collect();
        $prescriptionItems = collect();
        foreach ($quantities as $quantity) {
            $item = $sharedItem ?: $this->item(
                'DRUG-'.$this->nextId(),
                'Obat '.$this->sequence,
                'obat',
                1000,
                100,
                'REV-DRUG'
            );
            $items->push($item);
            $prescriptionItems->push(EResepItem::create([
                'id_eresep' => $eresep->id_eresep,
                'id_item' => $item->id_item,
                'nama_item_snapshot' => 'Resep '.$item->nama_item,
                'qty' => $quantity,
                'dosis' => '1x sehari',
                'aturan_pakai' => 'Sesudah makan',
                'catatan_item' => 'Catatan dokter',
            ]));
        }

        return compact('cashier', 'doctor', 'patient', 'rme', 'eresep', 'items', 'prescriptionItems') + [
            'item' => $items->first(),
        ];
    }

    private function selectRme(array $fixture): TransaksiPenjualan
    {
        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        return TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->firstOrFail();
    }

    private function transaction(array $fixture, ?string $eresepId = null): TransaksiPenjualan
    {
        $id = 'TRX-'.$this->nextId();

        return TransaksiPenjualan::create([
            'id_transaksi' => $id,
            'no_transaksi' => $id,
            'id_pasien' => $fixture['patient']->id_pasien,
            'id_dokter' => $fixture['doctor']->id_dokter,
            'id_kasir' => $fixture['cashier']->id_kasir,
            'id_rme' => $fixture['rme']->id_rme,
            'id_eresep' => $eresepId,
            'tgl_transaksi' => now()->toDateString(),
            'status_pembayaran' => 'unpaid',
        ]);
    }

    private function prescriptionDetails(TransaksiPenjualan $transaction)
    {
        return DetailTransaksi::where('id_transaksi', $transaction->id_transaksi)
            ->where('source', 'eresep')
            ->orderBy('id_detail')
            ->get();
    }

    private function prescriptionSnapshot(EResepItem $item): array
    {
        return $item->only([
            'id_eresep',
            'id_item',
            'nama_item_snapshot',
            'satuan_snapshot',
            'qty',
            'dosis',
            'aturan_pakai',
            'catatan_item',
        ]);
    }

    private function prescriptionHeaderSnapshot(EResep $eresep): array
    {
        $snapshot = $eresep->only([
            'id_rme',
            'id_pasien',
            'tgl_eresep',
            'catatan',
            'status_eresep',
            'source',
            'diagnosis_text',
            'notes',
        ]);
        $snapshot['tgl_eresep'] = $eresep->tgl_eresep?->toDateString();

        return $snapshot;
    }

    private function assertPrescriptionUnchanged(EResepItem $item, array $snapshot): void
    {
        $this->assertSame($snapshot, $item->refresh()->only(array_keys($snapshot)));
    }

    private function addSalesUnits(Item $item): void
    {
        $tablet = Satuan::create(['kode' => 'tablet', 'nama' => 'Tablet']);
        $strip = Satuan::create(['kode' => 'strip', 'nama' => 'Strip']);
        ItemUnit::create([
            'id_item' => $item->id_item,
            'satuan_id' => $tablet->id,
            'factor_to_base' => 1,
            'is_default' => true,
        ]);
        ItemUnit::create([
            'id_item' => $item->id_item,
            'satuan_id' => $strip->id,
            'factor_to_base' => 10,
            'is_default' => false,
        ]);
    }

    private function account(string $code): Coa
    {
        return Coa::firstOrCreate(['kode_akun' => $code], [
            'nama_akun' => $code,
            'tipe' => 'revenue',
        ]);
    }

    private function item(string $id, string $name, string $type, int $price, int $stock, string $account): Item
    {
        return Item::create([
            'id_item' => $id,
            'nama_item' => $name,
            'tipe_item' => $type,
            'satuan' => $type === 'jasa' ? 'layanan' : 'tablet',
            'harga_default' => $price,
            'stok' => $stock,
            'kode_akun_pendapatan' => $account,
            'is_active' => true,
        ]);
    }

    private function cashier(): Kasir
    {
        return Kasir::create([
            'id_kasir' => 'KS-'.$this->nextId(),
            'user_id' => $this->user('kasir')->id,
            'shift_jaga' => 1,
        ]);
    }

    private function doctor(): Dokter
    {
        return Dokter::create([
            'id_dokter' => 'DR-'.$this->nextId(),
            'user_id' => $this->user('dokter')->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function patient(): Pasien
    {
        $id = $this->nextId();

        return Pasien::create([
            'id_pasien' => 'PSN-'.$id,
            'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Pasien '.$id,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 4, '0', STR_PAD_LEFT);
    }
}
