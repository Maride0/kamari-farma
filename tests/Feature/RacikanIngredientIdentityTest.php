<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Services\EResepService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RacikanIngredientIdentityTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;
    private EResep $rx;
    private EResepRacikan $group;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->doctor = Dokter::orderBy('id_dokter')->firstOrFail();
        $this->rx = $this->prescription($this->doctor);
        $this->actingAs($this->doctor->user);
        // Persist historical manual fixtures directly: new service creation is structured-only in S2B.
        $this->group = EResepRacikan::create(['id_racikan' => 'S2A-LEGACY', 'id_eresep' => $this->rx->id_eresep,
            'nama_racikan' => 'Legacy test', 'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus']);
        $this->group->ingredients()->createMany([
            ['id_item' => 'OBT039', 'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'nama_item_snapshot' => 'Legacy Paracetamol', 'dosis' => 'Original note', 'catatan_item' => 'Additional note', 'urutan' => 1],
            ['id_item' => 'OBT019', 'qty' => '0.25', 'satuan_snapshot' => 'tablet', 'nama_item_snapshot' => 'Legacy Allopurinol', 'urutan' => 2],
        ]);
    }

    private function prescription(Dokter $doctor): EResep
    {
        $id = ++$this->sequence;
        $rme = Rme::create(['id_rme' => 'S2A-RME-'.$id, 'id_pasien' => Pasien::firstOrFail()->id_pasien,
            'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => Rme::STATUS_CLAIMED]);

        return EResep::create(['id_eresep' => 'S2A-RX-'.$id, 'id_rme' => $rme->id_rme,
            'id_pasien' => $rme->id_pasien, 'tgl_eresep' => today(), 'status_eresep' => 'draft']);
    }

    private function rows(): array
    {
        return $this->group->ingredients()->get()->map(fn ($row) => array_merge([
            'ingredient_id' => $row->id, 'id_item' => $row->id_item,
            'dosis' => $row->dosis, 'catatan_item' => $row->catatan_item,
        ], $row->isStructuredDose() ? ['dose_value' => $row->dose_value, 'dose_unit' => $row->dose_unit] : ['qty' => $row->qty, 'satuan_snapshot' => $row->satuan_snapshot]))->all();
    }

    private function update(array $rows, array $header = [])
    {
        return $this->put(route('dokter.ui.eresep.racikan.update', [$this->rx, $this->group]),
            array_merge(['nama_racikan' => 'Legacy test', 'qty_hasil' => 10, 'ingredients' => $rows], $header));
    }

    private function state(): string
    {
        return json_encode([DB::table('e_resep_racikans')->orderBy('id_racikan')->get(),
            DB::table('e_resep_racikan_ingredients')->orderBy('id')->get()]);
    }

    public function test_quantity_and_note_edits_preserve_primary_key_creation_time_and_other_rows(): void
    {
        $before = $this->group->ingredients()->get()->keyBy('id');
        $rows = $this->rows();
        $this->travel(1)->minutes();
        $rows[0]['qty'] = '0.125';
        $this->update($rows)->assertSessionHasNoErrors();
        $row = EResepRacikanIngredient::findOrFail($rows[0]['ingredient_id']);
        $this->assertSame('0.125', $row->qty);
        $this->assertSame($before[$row->id]->created_at->toDateTimeString(), $row->created_at->toDateTimeString());
        $this->assertSame($before[$rows[1]['ingredient_id']]->getAttributes(), EResepRacikanIngredient::findOrFail($rows[1]['ingredient_id'])->getAttributes());
        $rows[0]['dosis'] = 'Edited note';
        $rows[0]['catatan_item'] = 'Edited additional note';
        $this->update($rows)->assertSessionHasNoErrors();
        $this->assertSame('Edited note', $row->fresh()->dosis);
        $this->assertSame('Edited additional note', $row->fresh()->catatan_item);
        $this->assertSame($before->keys()->all(), $this->group->ingredients()->pluck('id')->all());
    }

    public function test_remove_add_and_reorder_reconcile_only_the_requested_rows(): void
    {
        $rows = $this->rows();
        $retained = $rows[1]['ingredient_id'];
        $removed = $rows[0]['ingredient_id'];
        $new = ['id_item' => 'OBT030', 'dose_value' => '50', 'dose_unit' => 'MG'];
        $this->update([$new, $rows[1]])->assertSessionHasNoErrors();
        $after = $this->group->ingredients()->get();
        $this->assertNull(EResepRacikanIngredient::find($removed));
        $this->assertSame($retained, $after[1]->id);
        $this->assertNotContains($after[0]->id, [$removed, $retained]);
        $this->assertSame('OBT030', $after[0]->id_item);
        $this->assertSame([1, 2], $after->pluck('urutan')->all());
        $ids = $after->pluck('id')->all();
        $this->update(array_reverse($this->rows()))->assertSessionHasNoErrors();
        $this->assertSame(array_reverse($ids), $this->group->ingredients()->pluck('id')->all());
    }

    public function test_existing_physical_snapshots_survive_current_master_changes(): void
    {
        $row = $this->group->ingredients()->firstOrFail();
        // Historical physical UNIT is deliberately preserved after the base-unit cleanup.
        $row->update(['satuan_snapshot' => 'UNIT', 'nama_item_snapshot' => 'Historical medicine name']);
        Item::findOrFail($row->id_item)->update(['nama_item' => 'Current medicine name']);
        $rows = $this->rows();
        $rows[0]['qty'] = '0.333';
        $this->update($rows)->assertSessionHasNoErrors();
        $this->assertSame('UNIT', $row->fresh()->satuan_snapshot);
        $this->assertSame('Historical medicine name', $row->fresh()->nama_item_snapshot);
        $this->assertSame('0.333', $row->fresh()->qty);
        $this->assertSame('Original note', $row->fresh()->dosis);
        $this->assertSame('Additional note', $row->fresh()->catatan_item);
    }

    public function test_duplicate_ids_rejected_before_any_changes(): void
    {
        $rows = $this->rows();
        $rows[1] = $rows[0];
        $rows[1]['ingredient_id'] = (string) $rows[0]['ingredient_id'];
        $before = $this->state();
        $this->update($rows, ['nama_racikan' => 'Must roll back'])->assertSessionHasErrors('racikan');
        $this->assertSame($before, $this->state());
    }

    public function test_foreign_cross_racikan_and_nonexistent_ids_are_rejected(): void
    {
        $service = app(EResepService::class);
        $otherGroup = $service->createRacikan($this->rx, $this->doctor, ['nama_racikan' => 'Other group', 'qty_hasil' => 1],
            [['id_item' => 'OBT039', 'dose_value' => '500', 'dose_unit' => 'MG']]);
        $otherDoctor = Dokter::where('id_dokter', '!=', $this->doctor->id_dokter)->firstOrFail();
        $foreignGroup = $service->createRacikan($this->prescription($otherDoctor), $otherDoctor, ['nama_racikan' => 'Foreign group', 'qty_hasil' => 1],
            [['id_item' => 'OBT039', 'dose_value' => '500', 'dose_unit' => 'MG']]);
        foreach ([$otherGroup->ingredients()->sole()->id, $foreignGroup->ingredients()->sole()->id, 999999] as $id) {
            $rows = $this->rows(); $rows[0]['ingredient_id'] = $id;
            $before = $this->state();
            $this->update($rows)->assertSessionHasErrors('racikan');
            $this->assertSame($before, $this->state());
        }
    }

    public function test_existing_medicine_or_unit_cannot_be_changed_in_place(): void
    {
        foreach ([['id_item' => 'OBT030'], ['satuan_snapshot' => 'mg']] as $change) {
            $rows = $this->rows(); $rows[0] = array_merge($rows[0], $change);
            $before = $this->state();
            $this->update($rows)->assertSessionHasErrors('racikan');
            $this->assertSame($before, $this->state());
        }
    }

    public function test_create_cannot_attach_an_existing_ingredient_id(): void
    {
        $before = $this->state();
        $this->post(route('dokter.ui.eresep.racikan.store', $this->rx), ['nama_racikan' => 'Forged new group', 'qty_hasil' => 10,
            'ingredients' => $this->rows()])->assertSessionHasErrors('racikan');
        $this->assertSame($before, $this->state());
    }

    public static function invalidIds(): array { return [[0], [-1], ['not-an-id'], ['1.5'], [['id' => 1]]]; }

    #[DataProvider('invalidIds')]
    public function test_malformed_existing_id_is_not_treated_as_a_new_row(mixed $id): void
    {
        $rows = $this->rows(); $rows[0]['ingredient_id'] = $id;
        $before = $this->state();
        $this->update($rows)->assertSessionHasErrors();
        $this->assertSame($before, $this->state());
    }

    public function test_stale_removed_id_is_rejected_without_resurrection_or_partial_updates(): void
    {
        $stale = $this->rows();
        $removed = $stale[1]['ingredient_id'];
        $this->update([$stale[0]])->assertSessionHasNoErrors();
        $before = $this->state();
        $stale[0]['qty'] = 9;
        $this->update($stale)->assertSessionHasErrors('racikan');
        $this->assertSame($before, $this->state());
        $this->assertNull(EResepRacikanIngredient::find($removed));
    }

    public function test_late_failure_rolls_back_header_updates_new_rows_and_removal(): void
    {
        $rows = $this->rows();
        $before = $this->state();
        $removed = $rows[1]['ingredient_id'];
        EResepRacikanIngredient::deleting(function ($row) use ($removed) {
            if ($row->id === $removed) throw new \RuntimeException('Simulated removal failure');
        });
        try {
            $rows[0]['qty'] = 4;
            $this->update([$rows[0], ['id_item' => 'OBT030', 'dose_value' => '50', 'dose_unit' => 'MG']], ['nama_racikan' => 'Must roll back'])
                ->assertSessionHasErrors('racikan');
            $this->assertSame($before, $this->state());
        } finally {
            EResepRacikanIngredient::flushEventListeners();
        }
    }

    public function test_final_and_closed_rme_reject_updates_and_keep_rows_unchanged(): void
    {
        foreach (['prescription', 'rme'] as $lock) {
            $this->rx->forceFill(['status_eresep' => $lock === 'prescription' ? 'final' : 'draft'])->save();
            $this->rx->rme()->firstOrFail()->update(['status_rme' => $lock === 'rme' ? Rme::STATUS_FINAL : Rme::STATUS_CLAIMED]);
            $this->rx->unsetRelation('rme');
            $before = $this->state();
            $this->update($this->rows())->assertSessionHasErrors('racikan');
            $this->assertSame($before, $this->state());
        }
    }

    public function test_pos_linked_ingredient_cannot_be_edited_even_if_prescription_is_reopened(): void
    {
        $row = $this->group->ingredients()->firstOrFail();
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'S2A-POS', 'no_transaksi' => 'S2A-POS', 'id_kasir' => Kasir::sole()->id_kasir,
            'tgl_transaksi' => today(), 'status_pembayaran' => 'unpaid', 'subtotal' => 0, 'total' => 0, 'diskon' => 0]);
        DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => $row->id_item,
            'e_resep_racikan_ingredient_id' => $row->id, 'e_resep_racikan_id' => $this->group->id_racikan,
            'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => '411']);
        $before = $this->state();
        $rows = $this->rows(); $rows[0]['qty'] = 2;
        $this->update($rows)->assertSessionHasErrors('racikan');
        $this->assertSame($before, $this->state());
    }

    public function test_ui_submits_existing_ids_and_new_template_contains_no_identity(): void
    {
        $html = $this->get(route('dokter.ui.eresep.show', $this->rx))->assertOk()->getContent();
        $dom = new \DOMDocument; @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@data-racikan-id="'.$this->group->id_racikan.'"]')->item(0);
        $this->assertSame(2, $xpath->query('.//input[@data-ingredient-id]', $form)->length);
        $this->assertSame(2, $xpath->query('.//input[@data-racikan-item-input and @readonly]', $form)->length);
        $this->assertSame(0, $xpath->query('//template[@id="racikan-ingredient-template"]//input[@data-ingredient-id]')->length);
        $this->assertStringContainsString('Jumlah per Bungkus', $html);
        $this->assertStringContainsString('Dosis per Bungkus', $html); // only new rows
        // Native/AJAX save reloads the page, so newly created rows receive their persistent IDs.
        $this->assertStringContainsString('window.location.reload()', $html);
    }

    public function test_repeated_updates_with_the_same_ids_do_not_duplicate_or_recreate_rows(): void
    {
        $rows = $this->rows();
        $ids = array_column($rows, 'ingredient_id');
        $created = $this->group->ingredients()->pluck('created_at', 'id')->map(fn ($date) => (string) $date)->all();
        $this->update($rows)->assertSessionHasNoErrors();
        $rows[0]['dosis'] = 'Second edit';
        $this->update($rows)->assertSessionHasNoErrors();
        $this->assertSame($ids, $this->group->ingredients()->pluck('id')->all());
        $this->assertSame($created, $this->group->ingredients()->pluck('created_at', 'id')->map(fn ($date) => (string) $date)->all());
        $this->assertSame(2, $this->group->ingredients()->count());
    }

    public function test_new_manual_rows_no_longer_accept_medicine_without_structured_strength(): void
    {
        $this->assertFalse(Item::findOrFail('OBT040')->dose_calculation_enabled);
        $this->post(route('dokter.ui.eresep.racikan.store', $this->rx), ['nama_racikan' => 'New manual', 'qty_hasil' => 10,
            'ingredients' => [['id_item' => 'OBT040', 'qty' => '0.5', 'satuan_snapshot' => 'tablet']]])->assertSessionHasErrors('racikan');
        $this->assertSame(2, $this->group->ingredients()->count());
    }

    public function test_service_rechecks_racikan_parent_after_locking_even_with_forged_relation(): void
    {
        $other = Dokter::where('id_dokter', '!=', $this->doctor->id_dokter)->firstOrFail();
        $foreign = app(EResepService::class)->createRacikan($this->prescription($other), $other,
            ['nama_racikan' => 'Foreign', 'qty_hasil' => 10], [['id_item' => 'OBT039', 'dose_value' => '500', 'dose_unit' => 'MG']]);
        $foreign->setRelation('eresep', $this->rx);
        $before = $this->state();
        try {
            app(EResepService::class)->updateRacikan($foreign, $this->doctor, ['nama_racikan' => 'Forged'], $this->rows());
            $this->fail('Forged parent accepted');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame($before, $this->state());
        }
    }

    public function test_other_doctor_and_cross_prescription_context_are_rejected(): void
    {
        $before = $this->state();
        $other = Dokter::where('id_dokter', '!=', $this->doctor->id_dokter)->firstOrFail();
        $this->actingAs($other->user);
        $this->update($this->rows())->assertForbidden();
        $this->assertSame($before, $this->state());
        $this->actingAs($this->doctor->user);
        $otherRx = $this->prescription($this->doctor);
        $this->put(route('dokter.ui.eresep.racikan.update', [$otherRx, $this->group]), ['nama_racikan' => 'Wrong context', 'qty_hasil' => 10, 'ingredients' => $this->rows()])->assertNotFound();
        $this->assertSame($before, $this->state());
    }
}
