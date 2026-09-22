<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Icd10Code;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RmeCancellationTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_active_cashier_can_delete_a_clean_draft_with_intake_complaint_without_deleting_patient(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_DRAFT, ['keluhan' => 'Keluhan dari pendaftaran']);
        $patientId = $rme->id_pasien;

        $this->actingAs($cashier)
            ->post(route('kasir.pendaftaran.cancel', $rme))
            ->assertRedirect(route('kasir.pendaftaran.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Kunjungan berhasil dibatalkan.');

        $this->assertDatabaseMissing('rmes', ['id_rme' => $rme->id_rme]);
        $this->assertDatabaseHas('pasiens', ['id_pasien' => $patientId]);
    }

    public function test_owning_doctor_can_delete_a_clean_claimed_rme_with_intake_complaint_without_deleting_patient(): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED, ['keluhan' => 'Keluhan dari pendaftaran']);
        $patientId = $rme->id_pasien;

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertRedirect(route('dokter.ui.rme.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Pemeriksaan berhasil dibatalkan.');

        $this->assertDatabaseMissing('rmes', ['id_rme' => $rme->id_rme]);
        $this->assertDatabaseHas('pasiens', ['id_pasien' => $patientId]);
    }

    public function test_doctor_cannot_cancel_a_waiting_draft(): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_DRAFT);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    #[DataProvider('cashierForbiddenStatuses')]
    public function test_cashier_cannot_cancel_claimed_or_final_rme(string $status): void
    {
        $cashier = $this->user('kasir');
        $rme = $this->rme($this->doctor(), $status);

        $this->actingAs($cashier)
            ->post(route('kasir.pendaftaran.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme, 'status_rme' => $status]);
    }

    public static function cashierForbiddenStatuses(): array
    {
        return [
            'claimed' => [Rme::STATUS_CLAIMED],
            'final' => [Rme::STATUS_FINAL],
        ];
    }

    public function test_doctor_cannot_cancel_another_doctors_claimed_rme(): void
    {
        $owner = $this->doctor();
        $other = $this->doctor();
        $rme = $this->rme($owner, Rme::STATUS_CLAIMED);

        $this->actingAs($other->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    public function test_doctor_cannot_cancel_a_final_rme(): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_FINAL);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    public function test_guests_and_other_roles_cannot_reach_cancellation_actions(): void
    {
        $rme = $this->rme($this->doctor(), Rme::STATUS_DRAFT);

        $this->post(route('kasir.pendaftaran.cancel', $rme))->assertRedirect(route('login'));
        $this->post(route('dokter.ui.rme.cancel', $rme))->assertRedirect(route('login'));

        $admin = $this->user('admin');
        $this->actingAs($admin)->post(route('kasir.pendaftaran.cancel', $rme))->assertForbidden();
        $this->actingAs($admin)->post(route('dokter.ui.rme.cancel', $rme))->assertForbidden();
        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    public function test_inactive_cashier_is_rejected(): void
    {
        $cashier = $this->user('kasir', 'inactive');
        $rme = $this->rme($this->doctor(), Rme::STATUS_DRAFT);

        $this->actingAs($cashier)
            ->post(route('kasir.pendaftaran.cancel', $rme))
            ->assertRedirect(route('login'));

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    public function test_recorded_examination_data_blocks_cashier_draft_cancellation(): void
    {
        $cashier = $this->user('kasir');
        $rme = $this->rme($this->doctor(), Rme::STATUS_DRAFT, ['pemeriksaan' => 'Data pemeriksaan']);

        $this->actingAs($cashier)
            ->post(route('kasir.pendaftaran.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', [
            'id_rme' => $rme->id_rme,
            'pemeriksaan' => 'Data pemeriksaan',
        ]);
    }

    #[DataProvider('blockingClinicalFields')]
    public function test_recorded_examination_fields_block_claimed_cancellation(string $field, mixed $value): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED, [$field => $value]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors([
                'rme' => 'RME tidak dapat dibatalkan karena data pemeriksaan sudah dicatat.',
            ]);

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    public static function blockingClinicalFields(): array
    {
        return [
            'examination' => ['pemeriksaan', 'Temuan pemeriksaan'],
            'blood pressure' => ['tekanan_darah', '120/80'],
            'pulse' => ['nadi', 80],
            'temperature' => ['suhu', 36.5],
            'respiratory rate' => ['rr', 18],
            'oxygen saturation' => ['spo2', 98],
            'weight' => ['berat_badan', 60],
            'height' => ['tinggi_badan', 165],
            'head circumference' => ['lingkar_kepala', 50],
            'abdominal circumference' => ['lingkar_perut', 80],
            'pain location' => ['lokasi_nyeri', 'Kepala'],
            'pain scale including zero' => ['skala_nyeri', 0],
            'assessment' => ['assessment', 'Assessment dokter'],
            'diagnosis' => ['diagnosis', 'Diagnosis dokter'],
            'diagnosis text' => ['diagnosis_text', 'Diagnosis tambahan'],
            'treatment' => ['tindakan', 'Tindakan dokter'],
        ];
    }

    public function test_icd10_diagnosis_blocks_claimed_cancellation(): void
    {
        $doctor = $this->doctor();
        $icd10 = Icd10Code::create(['code' => 'A00', 'name' => 'Test diagnosis']);
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED, ['icd10_code_id' => $icd10->id]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
    }

    public function test_whitespace_only_examination_text_does_not_block_cancellation(): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED, [
            'pemeriksaan' => '   ',
            'assessment' => "\n\t",
        ]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertRedirect(route('dokter.ui.rme.index'));

        $this->assertDatabaseMissing('rmes', ['id_rme' => $rme->id_rme]);
    }

    public function test_e_prescription_blocks_cancellation_and_is_preserved(): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $eresep = EResep::create([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $rme->id_pasien,
            'tgl_eresep' => now()->toDateString(),
        ]);
        DB::table('coas')->insert([
            'kode_akun' => 'RX-COA',
            'nama_akun' => 'Prescription test account',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $item = Item::create([
            'id_item' => 'ITEM-'.$this->nextId(),
            'nama_item' => 'Obat test',
            'tipe_item' => 'obat',
            'harga_default' => 1000,
            'kode_akun_pendapatan' => 'RX-COA',
            'is_active' => true,
        ]);
        $prescriptionItem = EResepItem::create([
            'id_eresep' => $eresep->id_eresep,
            'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item,
            'qty' => 1,
        ]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
        $this->assertDatabaseHas('e_reseps', ['id_eresep' => $eresep->id_eresep, 'id_rme' => $rme->id_rme]);
        $this->assertDatabaseHas('e_resep_items', [
            'id' => $prescriptionItem->id,
            'id_eresep' => $eresep->id_eresep,
        ]);
    }

    public function test_service_row_blocks_cancellation_and_is_preserved(): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $layanan = RmeLayanan::create([
            'id_rme' => $rme->id_rme,
            'jenis_layanan' => 'jasa',
            'nama_layanan' => 'Konsultasi',
            'qty' => 1,
            'tarif' => 100000,
        ]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
        $this->assertDatabaseHas('rme_layanans', ['id' => $layanan->id, 'id_rme' => $rme->id_rme]);
    }

    public function test_sales_transaction_and_downstream_payment_and_journal_block_cancellation_and_are_preserved(): void
    {
        $doctor = $this->doctor();
        $rme = $this->rme($doctor, Rme::STATUS_CLAIMED);
        $transaction = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-'.$this->nextId(),
            'no_transaksi' => 'INV-'.$this->nextId(),
            'id_pasien' => $rme->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'id_rme' => $rme->id_rme,
            'tgl_transaksi' => now()->toDateString(),
            'status_pembayaran' => 'pending',
        ]);
        DB::table('pembayarans')->insert([
            'id_pembayaran' => 'PAY-'.$this->nextId(),
            'id_transaksi' => $transaction->id_transaksi,
            'metode_pembayaran' => 'cash',
            'status_pembayaran' => 'unpaid',
            'gross_amount' => 0,
            'fee_mdr' => 0,
            'net_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('coas')->insert([
            'kode_akun' => 'TEST-COA',
            'nama_akun' => 'Test account',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('jurnal_entries')->insert([
            'tgl_jurnal' => now()->toDateString(),
            'ref_type' => 'revenue',
            'ref_id' => $transaction->id_transaksi,
            'kode_akun' => 'TEST-COA',
            'posisi_dr_cr' => 'D',
            'nominal' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($doctor->user)
            ->post(route('dokter.ui.rme.cancel', $rme))
            ->assertSessionHasErrors('rme');

        $this->assertDatabaseHas('rmes', ['id_rme' => $rme->id_rme]);
        $this->assertDatabaseHas('transaksi_penjualans', ['id_transaksi' => $transaction->id_transaksi, 'id_rme' => $rme->id_rme]);
        $this->assertDatabaseHas('pembayarans', ['id_transaksi' => $transaction->id_transaksi]);
        $this->assertDatabaseHas('jurnal_entries', ['ref_id' => $transaction->id_transaksi]);
    }

    public function test_role_specific_cancellation_actions_are_displayed_only_for_the_correct_state(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor();
        $draft = $this->rme($doctor, Rme::STATUS_DRAFT);
        $claimed = $this->rme($doctor, Rme::STATUS_CLAIMED);

        // Cashier cancellation remains available through the existing POST route;
        // the registration page now exposes it only on a linked queue row.
        $this->actingAs($cashier)->get(route('kasir.pendaftaran.index'))->assertOk();

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $draft))
            ->assertOk()
            ->assertDontSee('Batalkan Pemeriksaan');

        $this->actingAs($doctor->user)
            ->get(route('dokter.ui.rme.show', $claimed))
            ->assertOk()
            ->assertSee('Batalkan Pemeriksaan');
    }

    public function test_get_requests_do_not_cancel_or_mutate_rmes(): void
    {
        $cashier = $this->user('kasir');
        $doctor = $this->doctor();
        $draft = $this->rme($doctor, Rme::STATUS_DRAFT);
        $claimed = $this->rme($doctor, Rme::STATUS_CLAIMED);

        $this->actingAs($cashier)->get(route('kasir.pendaftaran.index'))->assertOk();
        $this->actingAs($doctor->user)->get(route('dokter.ui.rme.show', $claimed))->assertOk();

        $this->assertDatabaseHas('rmes', ['id_rme' => $draft->id_rme, 'status_rme' => Rme::STATUS_DRAFT]);
        $this->assertDatabaseHas('rmes', ['id_rme' => $claimed->id_rme, 'status_rme' => Rme::STATUS_CLAIMED]);
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => $status,
            'email_verified_at' => now(),
        ]);
    }

    private function doctor(): Dokter
    {
        $id = $this->nextId();

        return Dokter::create([
            'id_dokter' => 'DR-'.$id,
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

    private function rme(Dokter $doctor, string $status, array $overrides = []): Rme
    {
        return Rme::create(array_merge([
            'id_rme' => 'RME-'.$this->nextId(),
            'id_pasien' => $this->patient()->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'keluhan' => 'Keluhan intake',
            'status_rme' => $status,
        ], $overrides));
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 4, '0', STR_PAD_LEFT);
    }
}
