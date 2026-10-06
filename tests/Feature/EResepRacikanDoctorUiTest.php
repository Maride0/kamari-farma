<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EResepRacikanDoctorUiTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_owner_can_open_draft_racikan_ui_and_create_multiple_ingredients(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.eresep.show', $eresep))
            ->assertOk()
            ->assertSee('Obat Racikan')
            ->assertSee('+ Tambah Racikan')
            ->assertSee('<details data-add-racikan>', false)
            ->assertDontSee('<details data-add-racikan open', false)
            ->assertSee('data-cancel-racikan', false);

        $response = $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $eresep), [
            'nama_racikan' => 'Puyer Anak',
            'qty_hasil' => '10',
            'satuan_hasil_snapshot' => 'bungkus',
            'aturan_pakai' => '3x sehari 1 bungkus',
            'ingredients' => [
                ['id_item' => $items[0]->id_item, 'qty' => '0.5', 'satuan_snapshot' => 'mg'],
                ['id_item' => $items[1]->id_item, 'qty' => '2', 'satuan_snapshot' => 'tablet'],
            ],
        ]);

        $response->assertRedirect();
        $this->get(route('dokter.ui.eresep.show', $eresep))->assertOk()
            ->assertSee('Puyer Anak')->assertSee('Simpan Racikan')
            ->assertSee('<details data-add-racikan>', false)
            ->assertDontSee('<details data-add-racikan open', false);
        $this->assertDatabaseCount('e_resep_racikans', 1);
        $this->assertDatabaseCount('e_resep_racikan_ingredients', 2);
        $this->assertDatabaseHas('e_resep_racikan_ingredients', ['qty' => '0.500', 'satuan_snapshot' => 'mg']);
    }

    public function test_final_racikan_is_presented_read_only_and_other_doctor_is_forbidden(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $racikan = app(\App\Services\EResepService::class)->createRacikan($eresep, $doctor, [
            'nama_racikan' => 'Puyer', 'qty_hasil' => 10, 'satuan_hasil' => 'bungkus',
        ], [['id_item' => $items[0]->id_item, 'qty' => '0.5', 'satuan' => 'mg']]);
        $eresep->forceFill(['status_eresep' => 'final'])->save();

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.eresep.show', $eresep))
            ->assertOk()
            ->assertSee('Puyer')
            ->assertSee('0.500 mg')
            ->assertDontSee('Simpan Racikan')
            ->assertDontSee('Hapus Racikan')
            ->assertDontSee('data-add-racikan', false)
            ->assertDontSee('data-cancel-racikan', false);

        $other = $this->doctor('OTHER');
        $this->actingAs($other->user)->put(route('dokter.ui.eresep.racikan.update', [$eresep, $racikan]), [
            'nama_racikan' => 'Tidak boleh', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'bungkus',
            'ingredients' => [['id_item' => $items[0]->id_item, 'qty' => 1, 'satuan_snapshot' => 'mg']],
        ])->assertForbidden();
    }

    public function test_racikan_from_another_eresep_cannot_be_mutated_through_parent_tampering(): void
    {
        [$doctor, $first, $items] = $this->prescription();
        $secondRme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(), 'id_pasien' => $first->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(), 'status_rme' => Rme::STATUS_CLAIMED,
        ]);
        $second = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(), 'id_rme' => $secondRme->id_rme,
            'id_pasien' => $first->id_pasien, 'tgl_eresep' => now()->toDateString(), 'status_eresep' => 'draft',
        ]);
        $racikan = app(\App\Services\EResepService::class)->createRacikan($first, $doctor, [
            'nama_racikan' => 'Asli', 'qty_hasil' => 1, 'satuan_hasil' => 'bungkus',
        ], [['id_item' => $items[0]->id_item, 'qty' => 1, 'satuan' => 'mg']]);

        $this->actingAs($doctor->user)->put(route('dokter.ui.eresep.racikan.update', [$second, $racikan]), [
            'nama_racikan' => 'Pindah', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'bungkus',
            'ingredients' => [['id_item' => $items[0]->id_item, 'qty' => 1, 'satuan_snapshot' => 'mg']],
        ])->assertNotFound();

        $this->assertDatabaseHas('e_resep_racikans', ['id_racikan' => $racikan->id_racikan, 'id_eresep' => $first->id_eresep, 'nama_racikan' => 'Asli']);
    }

    public function test_racikan_only_and_mixed_prescriptions_finalize_through_the_doctor_ui(): void
    {
        [$doctor, $eresep, $items] = $this->prescription();
        $payload = [
            'nama_racikan' => 'Puyer UI', 'qty_hasil' => '10', 'satuan_hasil_snapshot' => 'bungkus',
            'ingredients' => [['id_item' => $items[0]->id_item, 'qty' => '0.5', 'satuan_snapshot' => 'mg']],
        ];
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $eresep), $payload)->assertRedirect();
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.finalize', $eresep), [
            'tgl_eresep' => now()->toDateString(), 'catatan' => '',
        ])->assertRedirect();
        $this->assertSame('final', $eresep->refresh()->status_eresep);
        $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.show', $eresep))->assertOk()->assertSee('Puyer UI')->assertDontSee('Tambah Racikan');

        [$doctor, $mixed, $items] = $this->prescription();
        EResepItem::create([
            'id_eresep' => $mixed->id_eresep, 'id_item' => $items[0]->id_item, 'nama_item_snapshot' => $items[0]->nama_item,
            'satuan_snapshot' => 'tablet', 'qty' => 1,
        ]);
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.racikan.store', $mixed), [
            'nama_racikan' => 'Campur', 'qty_hasil' => 1, 'satuan_hasil_snapshot' => 'kapsul',
            'ingredients' => [['id_item' => $items[1]->id_item, 'qty' => 1, 'satuan_snapshot' => 'mg']],
        ])->assertRedirect();
        $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.finalize', $mixed), [
            'tgl_eresep' => now()->toDateString(), 'catatan' => '',
            'items' => [['id' => EResepItem::where('id_eresep', $mixed->id_eresep)->value('id'), 'id_item' => $items[0]->id_item, 'qty' => 1]],
        ])->assertRedirect();
        $this->assertSame('final', $mixed->refresh()->status_eresep);
    }

    private function prescription(): array
    {
        $doctor = $this->doctor('OWNER');
        $patient = Pasien::create([
            'id_pasien' => 'PSN-'.$this->nextId(), 'no_rm' => 'RM-'.$this->nextId(), 'nama_pasien' => 'Pasien '.$this->nextId(),
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L',
        ]);
        $rme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(), 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(), 'status_rme' => Rme::STATUS_CLAIMED,
        ]);
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(), 'id_rme' => $rme->id_rme, 'id_pasien' => $patient->id_pasien,
            'tgl_eresep' => now()->toDateString(), 'status_eresep' => 'draft',
        ]);
        Coa::firstOrCreate(['kode_akun' => 'E3-REV'], ['nama_akun' => 'E3 test', 'tipe' => 'revenue']);
        $items = collect(['A', 'B'])->map(fn ($suffix) => Item::create([
            'id_item' => 'ITEM-'.$suffix.'-'.$this->nextId(), 'nama_item' => 'Obat '.$suffix, 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 100, 'kode_akun_pendapatan' => 'E3-REV', 'is_active' => true,
        ]))->all();

        return [$doctor, $eresep, $items];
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
