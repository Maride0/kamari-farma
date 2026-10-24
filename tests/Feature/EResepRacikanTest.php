<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Services\EResepService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class EResepRacikanTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_draft_eresep_can_contain_multiple_racikan_ingredients_and_ordinary_items(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        EResepItem::create([
            'id_eresep' => $eresep->id_eresep,
            'id_item' => $items[0]->id_item,
            'nama_item_snapshot' => 'Obat biasa',
            'satuan_snapshot' => 'tablet',
            'qty' => 1,
        ]);

        $racikan = app(EResepService::class)->createRacikan($eresep, $doctor, [
            'nama_racikan' => 'Puyer Anak',
            'qty_hasil' => 10,
            'satuan_hasil_snapshot' => 'bungkus',
            'aturan_pakai' => '3x sehari 1 bungkus',
        ], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 500, 'satuan' => 'tablet'],
            ['id_item' => $items[1]->id_item, 'dose_unit' => 'MG', 'dose_value' => 2, 'satuan' => 'tablet'],
        ]);

        $this->assertStringStartsWith('RCK', $racikan->id_racikan);
        $this->assertSame('10.000', $racikan->qty_hasil);
        $this->assertSame('bungkus', $racikan->satuan_hasil_snapshot);
        $this->assertCount(2, $racikan->ingredients);
        $this->assertSame(1, $racikan->ingredients[0]->urutan);
        $this->assertSame(2, $racikan->ingredients[1]->urutan);
        $this->assertCount(1, $eresep->refresh()->items);
        $this->assertFalse(Schema::hasColumn('e_resep_racikans', 'harga_satuan'));
        $this->assertFalse(Schema::hasColumn('e_resep_racikan_ingredients', 'subtotal'));
    }

    public function test_racikan_snapshots_are_not_rewritten_when_item_master_changes(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $racikan = app(EResepService::class)->createRacikan($eresep, $doctor, [
            'nama_racikan' => 'Racikan', 'qty_hasil' => '6.5', 'satuan_hasil' => 'sachet',
        ], [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1, 'satuan' => 'tablet']]);
        $ingredient = $racikan->ingredients->sole();

        $items[0]->update(['nama_item' => 'Nama Baru', 'satuan' => 'kapsul']);

        $this->assertSame('Obat ITEM-A', $ingredient->refresh()->nama_item_snapshot);
        $this->assertSame('TABLET', $ingredient->satuan_snapshot);
        $this->assertSame('6.500', $racikan->refresh()->qty_hasil);
    }

    public function test_clinical_fraction_is_preserved_with_the_items_explicit_clinical_unit(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $racikan = app(EResepService::class)->createRacikan($eresep, $doctor, [
            'nama_racikan' => 'Puyer', 'qty_hasil' => '10', 'satuan_hasil' => 'bungkus',
        ], [['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => '0.5', 'satuan' => 'tablet']]);

        $ingredient = $racikan->ingredients->sole();
        $this->assertSame('0.500000000000', $ingredient->qty);
        $this->assertSame('TABLET', $ingredient->satuan_snapshot);
    }

    public function test_ordinary_item_update_does_not_remove_or_change_racikan(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $ordinary = EResepItem::create([
            'id_eresep' => $eresep->id_eresep, 'id_item' => $items[0]->id_item,
            'nama_item_snapshot' => 'Obat biasa', 'satuan_snapshot' => 'tablet', 'qty' => 1,
        ]);
        $racikan = app(EResepService::class)->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[1]->id_item, 'dose_unit' => 'MG', 'dose_value' => 2],
        ]);

        app(EResepService::class)->updateDraft($eresep, $doctor, [], [[
            'id' => $ordinary->id, 'id_item' => $items[0]->id_item, 'qty' => 3,
        ]]);

        $this->assertSame(3, $ordinary->refresh()->qty);
        $this->assertDatabaseHas('e_resep_racikans', ['id_racikan' => $racikan->id_racikan]);
        $this->assertDatabaseHas('e_resep_racikan_ingredients', ['id_racikan' => $racikan->id_racikan, 'qty' => '2.000']);
    }

    public function test_racikan_update_and_single_delete_leave_other_prescription_content_intact(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $ordinary = EResepItem::create([
            'id_eresep' => $eresep->id_eresep, 'id_item' => $items[0]->id_item,
            'nama_item_snapshot' => 'Obat biasa', 'qty' => 1,
        ]);
        $service = app(EResepService::class);
        $first = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'Pertama', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
        $second = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'Kedua', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[1]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);

        $service->updateRacikan($first, $doctor, ['nama_racikan' => 'Pertama diperbarui'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 4],
        ]);
        $service->deleteRacikan($first, $doctor);

        $this->assertDatabaseHas('e_resep_items', ['id' => $ordinary->id]);
        $this->assertDatabaseHas('e_resep_racikans', ['id_racikan' => $second->id_racikan, 'nama_racikan' => 'Kedua']);
        $this->assertDatabaseMissing('e_resep_racikans', ['id_racikan' => $first->id_racikan]);
    }

    public function test_racikan_only_eresep_can_finalize_and_then_is_immutable(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $service = app(EResepService::class);
        $racikan = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'Puyer', 'qty_hasil' => 10, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);

        $service->finalize($eresep, $doctor);
        $this->assertSame('final', $eresep->refresh()->status_eresep);
        $this->assertDatabaseHas('e_resep_racikans', ['id_racikan' => $racikan->id_racikan, 'nama_racikan' => 'Puyer']);

        $this->expectException(RuntimeException::class);
        $service->updateRacikan($racikan, $doctor, ['nama_racikan' => 'Tidak boleh'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
    }

    public function test_draft_eresep_and_racikan_history_cannot_be_deleted(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $service = app(EResepService::class);
        $racikan = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
        $ingredientId = $racikan->ingredients->sole()->id;

        try {
            $service->deleteDrafts([$eresep->id_eresep], $doctor);
            $this->fail('Draft e-Resep history was deleted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('e-Resep merupakan riwayat klinis dan tidak dapat dihapus.', $exception->getMessage());
        }

        $this->assertDatabaseHas('e_reseps', ['id_eresep' => $eresep->id_eresep]);
        $this->assertDatabaseHas('e_resep_racikans', ['id_racikan' => $racikan->id_racikan]);
        $this->assertDatabaseHas('e_resep_racikan_ingredients', ['id' => $ingredientId]);
        $this->assertDatabaseHas('items', ['id_item' => $items[0]->id_item]);
    }

    public function test_multiple_racikans_have_stable_order_and_duplicate_ingredients_are_preserved(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $service = app(EResepService::class);
        $first = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'Pertama', 'qty_hasil' => 1, 'satuan_hasil' => 'botol'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 2],
        ]);
        $second = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'Kedua', 'qty_hasil' => 2, 'satuan_hasil' => 'kapsul'], [
            ['id_item' => $items[1]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);

        $ordered = $eresep->refresh()->racikans;
        $this->assertSame([$first->id_racikan, $second->id_racikan], $ordered->pluck('id_racikan')->all());
        $this->assertCount(2, $first->ingredients);
        $this->assertSame($items[0]->id_item, $first->ingredients[1]->id_item);
    }

    public function test_racikan_mutation_requires_claimed_rme_and_draft_eresep(): void
    {
        [$doctor, $eresep, $items] = $this->prescription(Rme::STATUS_CLAIMED);
        $service = app(EResepService::class);
        $racikan = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);

        $this->assertSame('R2', $service->updateRacikan($racikan, $doctor, ['nama_racikan' => 'R2'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 2],
        ])->nama_racikan);

        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $this->expectException(RuntimeException::class);
        $service->deleteRacikan($racikan, $doctor);
    }

    public function test_draft_or_final_rme_and_final_eresep_reject_racikan_mutation(): void
    {
        [$draftDoctor, $draftEresep, $items] = $this->prescription(Rme::STATUS_DRAFT);
        $this->expectException(RuntimeException::class);
        app(EResepService::class)->createRacikan($draftEresep, $draftDoctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
    }

    public function test_final_rme_and_final_eresep_reject_racikan_mutation(): void
    {
        [$doctor, $finalRmeEresep, $items] = $this->prescription(Rme::STATUS_FINAL);
        $this->expectException(RuntimeException::class);
        app(EResepService::class)->createRacikan($finalRmeEresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
    }

    public function test_final_eresep_rejects_racikan_mutation_on_claimed_rme(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $eresep->forceFill(['status_eresep' => 'final'])->save();

        $this->expectException(RuntimeException::class);
        app(EResepService::class)->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
    }

    public function test_other_doctor_and_unassigned_rme_cannot_mutate_racikan(): void
    {
        [$owner, $eresep, $items] = $this->prescription();
        $racikan = app(EResepService::class)->createRacikan($eresep, $owner, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
        $other = $this->doctor('OTHER');

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(EResepService::class)->updateRacikan($racikan, $other, ['nama_racikan' => 'X'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
    }

    public function test_unassigned_internal_rme_cannot_mutate_racikan(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $eresep->rme()->update(['id_dokter' => null]);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(EResepService::class)->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
    }

    public function test_invalid_ingredient_rolls_back_parent_and_children(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        try {
            app(EResepService::class)->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
                ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
                ['id_item' => 'SERVICE-NOT-FOUND', 'qty' => 1],
            ]);
            $this->fail('Invalid ingredient should fail atomically.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Bahan racikan', $exception->getMessage());
        }

        $this->assertDatabaseCount('e_resep_racikans', 0);
        $this->assertDatabaseCount('e_resep_racikan_ingredients', 0);
    }

    public function test_draft_racikan_deletes_with_children_but_final_racikan_cannot_be_deleted(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $service = app(EResepService::class);
        $racikan = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
        $ingredientId = $racikan->ingredients->sole()->id;
        $service->deleteRacikan($racikan, $doctor);
        $this->assertDatabaseMissing('e_resep_racikans', ['id_racikan' => $racikan->id_racikan]);
        $this->assertDatabaseMissing('e_resep_racikan_ingredients', ['id' => $ingredientId]);

        $racikan = $service->createRacikan($eresep, $doctor, ['nama_racikan' => 'R', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus'], [
            ['id_item' => $items[0]->id_item, 'dose_unit' => 'MG', 'dose_value' => 1],
        ]);
        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $this->expectException(RuntimeException::class);
        $service->deleteRacikan($racikan, $doctor);
    }

    private function prescription(string $rmeStatus = Rme::STATUS_CLAIMED): array
    {
        $doctor = $this->doctor('OWNER');
        $patient = Pasien::create([
            'id_pasien' => 'PSN-'.$this->nextId(), 'no_rm' => 'RM-'.$this->nextId(),
            'nama_pasien' => 'Pasien '.$this->nextId(), 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L',
        ]);
        $rme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(), 'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => now()->toDateString(), 'status_rme' => $rmeStatus,
        ]);
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(), 'id_rme' => $rme->id_rme,
            'id_pasien' => $patient->id_pasien, 'tgl_eresep' => now()->toDateString(),
        ]);

        return [$doctor, $eresep, [$this->item('A'), $this->item('B')]];
    }

    private function item(string $suffix): Item
    {
        Coa::firstOrCreate(['kode_akun' => 'RAC-REV'], ['nama_akun' => 'Racikan test', 'tipe' => 'revenue']);
        $item = Item::create([
            'id_item' => 'ITEM-'.$suffix.'-'.$this->nextId(), 'nama_item' => 'Obat ITEM-'.$suffix,
            'tipe_item' => 'obat', 'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 100,
            'kode_akun_pendapatan' => 'RAC-REV', 'is_active' => true,
        ]);
        $unit = \App\Models\Satuan::firstOrCreate(['kode' => 'TABLET'], ['nama' => 'Tablet']);
        $item->itemUnits()->create(['satuan_id' => $unit->id, 'factor_to_base' => 1, 'is_default' => true]);
        $item->update(['strength_value' => '1', 'strength_unit' => 'MG', 'strength_denominator_unit' => 'TABLET', 'dose_calculation_enabled' => true]);

        return $item;
    }

    private function doctor(string $suffix): Dokter
    {
        $user = \App\Models\User::factory()->create(['role' => 'dokter', 'status' => 'active', 'email_verified_at' => now()]);

        return Dokter::create(['id_dokter' => 'DR-'.$suffix.'-'.$this->nextId(), 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT);
    }
}
