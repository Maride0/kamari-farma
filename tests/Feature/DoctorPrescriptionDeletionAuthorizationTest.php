<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\EResepService;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailBehavior;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DoctorPrescriptionDeletionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_doctor_can_cancel_own_draft_and_items_are_cascade_deleted(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'draft');

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertRedirect(route('dokter.ui.rme.show', $prescription['rme']))
            ->assertSessionHas('success', 'e-Resep berhasil dibatalkan.');

        $this->assertPrescriptionMissing($prescription);
        $this->assertDatabaseHas('rmes', ['id_rme' => $prescription['rme']->id_rme]);
    }

    public function test_doctor_can_bulk_delete_multiple_own_drafts_and_duplicate_ids_are_normalized(): void
    {
        $doctor = $this->doctor();
        $first = $this->prescription($doctor, 'draft');
        $second = $this->prescription($doctor, 'draft');

        $this->actingAs($doctor->user)
            ->from(route('dokter.ui.eresep.index'))
            ->post(route('dokter.ui.eresep.bulkDelete'), [
                'ids' => [$second['eresep']->id_eresep, $first['eresep']->id_eresep, $first['eresep']->id_eresep],
            ])
            ->assertRedirect(route('dokter.ui.eresep.index'))
            ->assertSessionHas('success', '2 e-Resep berhasil dihapus.');

        $this->assertPrescriptionMissing($first);
        $this->assertPrescriptionMissing($second);
    }

    public function test_single_final_prescription_cannot_be_deleted(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'final');

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertSessionHasErrors(['eresep' => 'e-Resep final tidak dapat dihapus.']);

        $this->assertPrescriptionPresent($prescription);
    }

    #[DataProvider('otherDoctorStatuses')]
    public function test_doctor_cannot_delete_another_doctors_prescription(string $status): void
    {
        $owner = $this->doctor();
        $other = $this->doctor();
        $prescription = $this->prescription($owner, $status);

        $this->actingAs($other->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertForbidden();

        $this->assertPrescriptionPresent($prescription);
    }

    public static function otherDoctorStatuses(): array
    {
        return [
            'draft' => ['draft'],
            'final' => ['final'],
        ];
    }

    public function test_mixed_bulk_selection_with_final_prescription_is_atomic(): void
    {
        $doctor = $this->doctor();
        $draft = $this->prescription($doctor, 'draft');
        $final = $this->prescription($doctor, 'final');

        $this->bulkDelete($doctor, [$draft, $final])
            ->assertSessionHasErrors('eresep');

        $this->assertPrescriptionPresent($draft);
        $this->assertPrescriptionPresent($final);
    }

    #[DataProvider('otherDoctorStatuses')]
    public function test_mixed_bulk_selection_with_another_doctors_record_is_atomic(string $status): void
    {
        $doctor = $this->doctor();
        $other = $this->doctor();
        $own = $this->prescription($doctor, 'draft');
        $foreign = $this->prescription($other, $status);

        $this->bulkDelete($doctor, [$own, $foreign])->assertForbidden();

        $this->assertPrescriptionPresent($own);
        $this->assertPrescriptionPresent($foreign);
    }

    public function test_mixed_bulk_selection_with_missing_id_is_atomic(): void
    {
        $doctor = $this->doctor();
        $draft = $this->prescription($doctor, 'draft');

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.bulkDelete'), [
                'ids' => [$draft['eresep']->id_eresep, 'ER-MISSING'],
            ])
            ->assertSessionHasErrors('eresep');

        $this->assertPrescriptionPresent($draft);
    }

    public function test_orphaned_prescription_is_rejected(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'draft');
        DB::table('e_reseps')->where('id_eresep', $prescription['eresep']->id_eresep)->update(['id_rme' => null]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertSessionHasErrors('eresep');

        $this->assertPrescriptionPresent($prescription);
    }

    public function test_prescription_with_unassigned_rme_is_rejected(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'draft');
        // Simulate a legacy unassigned database record; normal model updates now forbid clearing attribution.
        Rme::whereKey($prescription['rme']->id_rme)->update(['id_dokter' => null]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertForbidden();

        $this->assertPrescriptionPresent($prescription);
    }

    public function test_linked_sales_transaction_blocks_deletion_and_every_record_is_preserved(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'draft');
        $transaction = $this->transaction($prescription, $prescription['eresep']->id_eresep);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertSessionHasErrors('eresep');

        $this->assertPrescriptionPresent($prescription);
        $this->assertDatabaseHas('transaksi_penjualans', [
            'id_transaksi' => $transaction->id_transaksi,
            'id_eresep' => $prescription['eresep']->id_eresep,
        ]);
    }

    public function test_linked_transaction_detail_blocks_deletion_and_preserves_header_item_transaction_and_detail(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'draft');
        $transaction = $this->transaction($prescription);
        $detail = DetailTransaksi::create([
            'id_transaksi' => $transaction->id_transaksi,
            'id_item' => $prescription['item']->id_item,
            'eresep_item_id' => $prescription['prescriptionItem']->id,
            'nama_item_snapshot' => 'Salinan POS',
            'satuan_snapshot' => 'tablet',
            'qty' => 1,
            'harga_satuan' => 1000,
            'subtotal' => 1000,
            'kode_akun_pendapatan' => 'RX-REV',
            'source' => 'eresep',
        ]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertSessionHasErrors('eresep');

        $this->assertPrescriptionPresent($prescription);
        $this->assertDatabaseHas('transaksi_penjualans', ['id_transaksi' => $transaction->id_transaksi]);
        $this->assertDatabaseHas('detail_transaksis', [
            'id_detail' => $detail->id_detail,
            'eresep_item_id' => $prescription['prescriptionItem']->id,
        ]);
    }

    public function test_index_only_renders_selection_checkbox_for_own_draft(): void
    {
        $doctor = $this->doctor();
        $draft = $this->prescription($doctor, 'draft');
        $final = $this->prescription($doctor, 'final');

        $response = $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.index'));

        $response->assertOk()
            ->assertSee('value="'.$draft['eresep']->id_eresep.'"', false)
            ->assertDontSee('value="'.$final['eresep']->id_eresep.'"', false);
    }

    public function test_guest_cannot_reach_single_or_bulk_deletion(): void
    {
        $prescription = $this->prescription($this->doctor(), 'draft');

        $this->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertRedirect(route('login'));
        $this->post(route('dokter.ui.eresep.bulkDelete'), ['ids' => [$prescription['eresep']->id_eresep]])
            ->assertRedirect(route('login'));

        $this->assertPrescriptionPresent($prescription);
    }

    #[DataProvider('forbiddenRoles')]
    public function test_non_doctor_roles_cannot_reach_deletion(string $role): void
    {
        $prescription = $this->prescription($this->doctor(), 'draft');

        $this->actingAs($this->user($role))
            ->post(route('dokter.ui.eresep.bulkDelete'), ['ids' => [$prescription['eresep']->id_eresep]])
            ->assertForbidden();

        $this->assertPrescriptionPresent($prescription);
    }

    public static function forbiddenRoles(): array
    {
        return [
            'admin' => ['admin'],
            'cashier' => ['kasir'],
        ];
    }

    public function test_inactive_doctor_is_rejected(): void
    {
        $doctor = $this->doctor('inactive');
        $prescription = $this->prescription($doctor, 'draft');

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertRedirect(route('login'));

        $this->assertPrescriptionPresent($prescription);
    }

    public function test_unverified_doctor_is_rejected_by_verified_middleware(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'draft');
        $attributes = $doctor->user->getAttributes();
        $attributes['email_verified_at'] = null;
        $unverified = new VerifiableTestUser;
        $unverified->setRawAttributes($attributes, true);
        $unverified->exists = true;

        $this->actingAs($unverified)
            ->post(route('dokter.ui.eresep.cancel', $prescription['eresep']->id_eresep))
            ->assertRedirect(route('verification.notice'));

        $this->assertPrescriptionPresent($prescription);
    }

    public function test_deletion_routes_retain_auth_verified_and_doctor_middleware(): void
    {
        foreach (['dokter.ui.eresep.cancel', 'dokter.ui.eresep.bulkDelete'] as $name) {
            $middleware = app('router')->getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('auth', $middleware);
            $this->assertContains('verified', $middleware);
            $this->assertContains('role:dokter', $middleware);
        }
    }

    public function test_service_reloads_current_status_before_deletion(): void
    {
        $doctor = $this->doctor();
        $prescription = $this->prescription($doctor, 'draft');
        $staleId = $prescription['eresep']->id_eresep;
        $prescription['eresep']->status_eresep = 'final';
        $prescription['eresep']->save();

        try {
            app(EResepService::class)->deleteDrafts([$staleId], $doctor);
            $this->fail('A prescription finalized after an earlier read must not be deleted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('e-Resep final tidak dapat dihapus.', $exception->getMessage());
        }

        $this->assertPrescriptionPresent($prescription);
    }

    private function bulkDelete(Dokter $doctor, array $prescriptions)
    {
        return $this->actingAs($doctor->user)->post(route('dokter.ui.eresep.bulkDelete'), [
            'ids' => array_map(
                static fn (array $prescription) => $prescription['eresep']->id_eresep,
                $prescriptions
            ),
        ]);
    }

    private function prescription(Dokter $doctor, string $status): array
    {
        $patient = $this->patient();
        $rme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(),
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => $status === 'final' ? Rme::STATUS_FINAL : Rme::STATUS_CLAIMED,
        ]);
        $eresep = new EResep([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $patient->id_pasien,
            'tgl_eresep' => now()->toDateString(),
        ]);
        $eresep->status_eresep = $status;
        $eresep->save();
        $item = $this->item();
        $prescriptionItem = EResepItem::create([
            'id_eresep' => $eresep->id_eresep,
            'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item,
            'qty' => 2,
        ]);

        return compact('patient', 'rme', 'eresep', 'item', 'prescriptionItem');
    }

    private function transaction(array $prescription, ?string $eresepId = null): TransaksiPenjualan
    {
        $id = 'TRX-'.$this->nextId();

        return TransaksiPenjualan::create([
            'id_transaksi' => $id,
            'no_transaksi' => $id,
            'id_pasien' => $prescription['patient']->id_pasien,
            'id_dokter' => $prescription['rme']->id_dokter,
            'id_rme' => $prescription['rme']->id_rme,
            'id_eresep' => $eresepId,
            'tgl_transaksi' => now()->toDateString(),
            'status_pembayaran' => 'unpaid',
        ]);
    }

    private function item(): Item
    {
        DB::table('coas')->insertOrIgnore([
            'kode_akun' => 'RX-REV',
            'nama_akun' => 'Pendapatan obat test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $id = 'ITEM-'.$this->nextId();

        return Item::create([
            'id_item' => $id,
            'nama_item' => 'Obat '.$id,
            'tipe_item' => 'obat',
            'satuan' => 'tablet',
            'harga_default' => 1000,
            'stok' => 100,
            'kode_akun_pendapatan' => 'RX-REV',
            'is_active' => true,
        ]);
    }

    private function doctor(string $status = 'active'): Dokter
    {
        return Dokter::create([
            'id_dokter' => 'DR-'.$this->nextId(),
            'user_id' => $this->user('dokter', $status)->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => $status,
            'email_verified_at' => now(),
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

    private function assertPrescriptionPresent(array $prescription): void
    {
        $this->assertDatabaseHas('e_reseps', ['id_eresep' => $prescription['eresep']->id_eresep]);
        $this->assertDatabaseHas('e_resep_items', [
            'id' => $prescription['prescriptionItem']->id,
            'id_eresep' => $prescription['eresep']->id_eresep,
        ]);
    }

    private function assertPrescriptionMissing(array $prescription): void
    {
        $this->assertDatabaseMissing('e_reseps', ['id_eresep' => $prescription['eresep']->id_eresep]);
        $this->assertDatabaseMissing('e_resep_items', ['id' => $prescription['prescriptionItem']->id]);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 5, '0', STR_PAD_LEFT);
    }
}

class VerifiableTestUser extends User implements MustVerifyEmailContract
{
    use MustVerifyEmailBehavior;
}
