<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\DoctorPracticeSchedule;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\JurnalEntry;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\PrescriptionPickupQueue;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\MasterDataDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MasterDataDeletionIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashierUser;

    private Kasir $cashier;

    private Coa $revenue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create([
            'role' => 'admin', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $this->cashierUser = User::factory()->create([
            'role' => 'kasir', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $this->cashier = Kasir::create([
            'id_kasir' => 'R3-K', 'user_id' => $this->cashierUser->id, 'shift_jaga' => 1,
        ]);
        $this->revenue = Coa::create([
            'kode_akun' => 'R3-REV', 'nama_akun' => 'Pendapatan Uji R3',
            'tipe' => 'pendapatan', 'status' => 'aktif',
        ]);
    }

    public function test_patient_with_registration_cannot_be_deleted_directly_or_as_single_bulk_selection(): void
    {
        $patient = $this->patient('R3-P1');
        $doctor = $this->doctor('R3-D1');
        $registration = $this->registration($patient, $doctor, 'R3-REG-1');

        $this->assertFalse(app(MasterDataDeletionService::class)->deletePatient($patient));
        $response = $this->actingAs($this->cashierUser)
            ->post(route('kasir.pasien.bulk-delete'), ['ids' => [$patient->id_pasien]])
            ->assertRedirect(route('kasir.pasien.index'))
            ->assertSessionHas('success', '0 data berhasil dihapus. 1 data tidak dapat dihapus karena sudah memiliki riwayat.');

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertNotNull($patient->fresh());
        $this->assertNotNull($registration->fresh());
    }

    public function test_patient_bulk_delete_removes_unused_rows_and_skips_every_protected_row(): void
    {
        $protected = $this->patient('R3-P2');
        $unused = $this->patient('R3-P3');
        $doctor = $this->doctor('R3-D2');
        $registration = $this->registration($protected, $doctor, 'R3-REG-2');

        $this->actingAs($this->cashierUser)
            ->post(route('kasir.pasien.bulk-delete'), ['ids' => [$protected->id_pasien, $unused->id_pasien]])
            ->assertRedirect(route('kasir.pasien.index'))
            ->assertSessionHas('success', '1 data berhasil dihapus. 1 data tidak dapat dihapus karena sudah memiliki riwayat.');

        $this->assertNotNull($protected->fresh());
        $this->assertNull($unused->fresh());
        $this->assertNotNull($registration->fresh());
    }

    public function test_referenced_item_is_deactivated_and_prescription_history_is_preserved(): void
    {
        $patient = $this->patient('R3-P4');
        $item = $this->item('R3-I1');
        $prescription = EResep::create([
            'id_eresep' => 'R3-E1', 'id_pasien' => $patient->id_pasien, 'tgl_eresep' => today(),
        ]);
        $prescription->forceFill(['source' => 'external', 'status_eresep' => 'draft'])->save();
        $line = $prescription->items()->create([
            'id_item' => $item->id_item, 'nama_item_snapshot' => $item->nama_item, 'qty' => 1,
        ]);

        $this->actingAs($this->admin)
            ->delete(route('admin.items.destroy', $item))
            ->assertRedirect()
            ->assertSessionHas('success', 'Item sudah digunakan atau diperlukan sistem, sehingga dinonaktifkan.');

        $this->assertFalse($item->fresh()->is_active);
        $this->assertNotNull($line->fresh());
    }

    public function test_unused_item_can_be_deleted_and_mixed_bulk_is_not_an_sql_failure(): void
    {
        $unused = $this->item('R3-I2');
        $protected = $this->item('R3-I3');
        $patient = $this->patient('R3-P5');
        $prescription = EResep::create([
            'id_eresep' => 'R3-E2', 'id_pasien' => $patient->id_pasien, 'tgl_eresep' => today(),
        ]);
        $prescription->forceFill(['source' => 'external', 'status_eresep' => 'draft'])->save();
        $prescription->items()->create(['id_item' => $protected->id_item, 'qty' => 1]);

        $this->actingAs($this->admin)
            ->post(route('admin.items.bulk-delete'), ['items' => [$unused->id_item, $protected->id_item]])
            ->assertRedirect()
            ->assertSessionHas('success', '1 item berhasil dihapus. 1 item tidak dapat dihapus dan telah dinonaktifkan.');

        $this->assertNull($unused->fresh());
        $this->assertFalse($protected->fresh()->is_active);
        $this->assertDatabaseHas('e_resep_items', ['id_eresep' => 'R3-E2', 'id_item' => 'R3-I3']);
    }

    public function test_referenced_unit_cannot_be_deleted_or_have_its_stable_code_changed(): void
    {
        $unit = Satuan::create(['kode' => 'r3-unit', 'nama' => 'Unit R3']);
        $item = $this->item('R3-I4');
        ItemUnit::create([
            'id_item' => $item->id_item, 'satuan_id' => $unit->id,
            'factor_to_base' => 1, 'is_default' => true,
        ]);

        $this->actingAs($this->admin)
            ->delete(route('admin.satuan.destroy', $unit))
            ->assertRedirect()
            ->assertSessionHas('error', 'Satuan sudah digunakan pada item dan tidak dapat dihapus.');
        $this->put(route('admin.satuan.update', $unit), ['kode' => 'changed', 'nama' => 'Nama Baru'])
            ->assertSessionHasErrors('kode');

        $this->assertSame('r3-unit', $unit->fresh()->kode);
        $this->assertDatabaseHas('item_units', ['id_item' => $item->id_item, 'satuan_id' => $unit->id]);
    }

    public function test_referenced_doctor_and_schedule_cannot_be_deleted(): void
    {
        $patient = $this->patient('R3-P6');
        $doctor = $this->doctor('R3-D3');
        $schedule = $doctor->practiceSchedules()->create([
            'weekday' => 1,
            'start_time' => '08:00', 'end_time' => '10:00',
        ]);
        $registration = $this->registration($patient, $doctor, 'R3-REG-3', $schedule);

        $this->actingAs($this->admin)
            ->delete(route('admin.dokter.schedules.destroy', [$doctor, $schedule->id]))
            ->assertSessionHasErrors('schedule');
        $this->delete(route('admin.dokter.destroy', $doctor))->assertSessionHasErrors('dokter');

        $this->assertNotNull($schedule->fresh());
        $this->assertNotNull($doctor->fresh());
        $this->assertNotNull($registration->fresh());
    }

    public function test_referenced_coa_and_canonical_header_are_protected(): void
    {
        $coa = Coa::create([
            'kode_akun' => 'R3-COA', 'nama_akun' => 'Akun Riwayat R3',
            'tipe' => 'aset', 'status' => 'aktif',
        ]);
        $entry = JurnalEntry::create([
            'tgl_jurnal' => today(), 'ref_type' => 'r3-test', 'ref_id' => 'R3-J1',
            'keterangan' => 'Riwayat R3', 'kode_akun' => $coa->kode_akun,
            'posisi_dr_cr' => 'D', 'nominal' => 1000,
        ]);
        $header = CoaHeader::create([
            'code' => '11', 'name' => 'Kas', 'normal_balance' => 'D',
        ]);

        $this->actingAs($this->admin)
            ->delete(route('admin.coa.destroy', $coa))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertFalse(app(MasterDataDeletionService::class)->deleteCoaHeader($header));
        $this->assertNotNull($coa->fresh());
        $this->assertNotNull($entry->fresh());
        $this->assertNotNull($header->fresh());
    }

    public function test_unused_coa_and_unit_can_still_be_deleted(): void
    {
        $this->assertFalse(Schema::hasTable('coa_opening_balances'));
        $coa = Coa::create([
            'kode_akun' => 'R3-FREE', 'nama_akun' => 'Akun Bebas R3',
            'tipe' => 'aset', 'status' => 'aktif',
        ]);
        $unit = Satuan::create(['kode' => 'r3-free', 'nama' => 'Unit Bebas R3']);

        $this->actingAs($this->admin)->delete(route('admin.coa.destroy', $coa))->assertSessionHas('success');
        $this->delete(route('admin.satuan.destroy', $unit))->assertSessionHas('success');

        $this->assertNull($coa->fresh());
        $this->assertNull($unit->fresh());
    }

    public function test_configured_coa_remains_protected_without_opening_balances(): void
    {
        $coa = Coa::create(['kode_akun' => 'R3-CONFIG', 'nama_akun' => 'Bank Uji', 'tipe' => 'aset']);
        \App\Models\Setting::set('coa_bank_code', $coa->kode_akun);

        $this->assertFalse(app(MasterDataDeletionService::class)->deleteCoa($coa));
        $this->assertNotNull($coa->fresh());
    }

    public function test_honor_settlement_still_protects_its_payment_account_and_creator(): void
    {
        $coa = Coa::create(['kode_akun' => 'R3-HONOR', 'nama_akun' => 'Bank Honor', 'tipe' => 'aset']);
        $doctor = $this->doctor('R3-HDOC');
        $creator = User::factory()->create(['role' => 'kasir', 'status' => 'active']);
        $id = DB::table('doctor_fee_settlements')->insertGetId([
            'doctor_id' => $doctor->id_dokter, 'doctor_name_snapshot' => 'Dokter Historis',
            'period_year' => 2026, 'period_month' => 10, 'total_amount' => 1000,
            'payment_source' => 'bank', 'payment_account_code' => $coa->kode_akun,
            'payment_account_name_snapshot' => $coa->nama_akun, 'paid_at' => now(),
            'settlement_reference' => 'HF-R3-SAFEGUARD', 'created_by' => $creator->id,
            'facility_name_snapshot' => 'Kamari Farma',
        ]);
        $before = DB::table('doctor_fee_settlements')->where('id', $id)->first();

        $this->assertFalse(app(MasterDataDeletionService::class)->deleteCoa($coa));
        $this->actingAs($this->admin)->delete(route('admin.users.destroy', $creator))->assertSessionHasErrors('user');
        $this->assertNotNull($coa->fresh());
        $this->assertNotNull($creator->fresh());
        $this->assertEquals($before, DB::table('doctor_fee_settlements')->where('id', $id)->first());
    }

    public function test_unreferenced_user_can_be_deleted_without_opening_balance_table(): void
    {
        $this->assertFalse(Schema::hasTable('coa_opening_balances'));
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active']);

        $this->actingAs($this->admin)->delete(route('admin.users.destroy', $user))->assertSessionHas('success');
        $this->assertNull($user->fresh());
    }

    public function test_user_with_cashier_transaction_is_not_cascade_deleted(): void
    {
        $transaction = TransaksiPenjualan::create([
            'id_transaksi' => 'R3-T1', 'no_transaksi' => 'R3-T1',
            'id_kasir' => $this->cashier->id_kasir, 'tgl_transaksi' => today(),
            'subtotal' => 0, 'diskon' => 0, 'total' => 0, 'status_pembayaran' => 'unpaid',
        ]);

        $this->actingAs($this->admin)
            ->delete(route('admin.users.destroy', $this->cashierUser))
            ->assertSessionHasErrors('user');

        $this->assertNotNull($this->cashierUser->fresh());
        $this->assertNotNull($this->cashier->fresh());
        $this->assertNotNull($transaction->fresh());
    }

    public function test_user_with_prescription_pickup_actor_history_cannot_be_deleted(): void
    {
        $actor = User::factory()->create([
            'role' => 'kasir', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $transaction = TransaksiPenjualan::create([
            'id_transaksi' => 'R3-T2', 'no_transaksi' => 'R3-T2',
            'id_kasir' => $this->cashier->id_kasir, 'tgl_transaksi' => today(),
            'subtotal' => 0, 'diskon' => 0, 'total' => 0, 'status_pembayaran' => 'unpaid',
        ]);
        $queue = PrescriptionPickupQueue::create([
            'id_queue' => 'R3-Q1', 'id_transaksi' => $transaction->id_transaksi,
            'queue_date' => today(), 'queue_number' => 1, 'queued_at' => now(),
            'status' => PrescriptionPickupQueue::STATUS_COMPLETED,
            'preparing_by' => $actor->id, 'completed_by' => $actor->id,
        ]);

        $this->actingAs($this->admin)
            ->delete(route('admin.users.destroy', $actor))
            ->assertSessionHasErrors('user');

        $this->assertNotNull($actor->fresh());
        $this->assertSame($actor->id, $queue->fresh()->preparing_by);
        $this->assertSame($actor->id, $queue->completed_by);
    }

    private function patient(string $id): Pasien
    {
        return Pasien::create([
            'id_pasien' => $id, 'no_rm' => 'RM-'.$id, 'nama_pasien' => 'Pasien '.$id,
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'no_telp' => '08'.substr(md5($id), 0, 10),
        ]);
    }

    private function doctor(string $id): Dokter
    {
        $user = User::factory()->create([
            'role' => 'dokter', 'status' => 'active', 'email_verified_at' => now(),
        ]);

        return Dokter::create(['id_dokter' => $id, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function item(string $id): Item
    {
        return Item::create([
            'id_item' => $id, 'nama_item' => 'Item '.$id, 'tipe_item' => 'lainnya',
            'satuan' => 'unit', 'harga_default' => 1000, 'stok' => 10,
            'kode_akun_pendapatan' => $this->revenue->kode_akun, 'is_active' => true,
        ]);
    }

    private function registration(
        Pasien $patient,
        Dokter $doctor,
        string $id,
        ?DoctorPracticeSchedule $schedule = null,
    ): VisitRegistration {
        return VisitRegistration::create([
            'id_registrasi' => $id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'doctor_practice_schedule_id' => $schedule?->id,
            'service_date' => today(),
            'session_start_at' => now()->startOfHour(),
            'session_end_at' => now()->startOfHour()->addHours(2),
            'queue_number' => 1,
            'source' => VisitRegistration::SOURCE_WALK_IN,
            'attendance_status' => VisitRegistration::ATTENDANCE_ARRIVED,
            'queue_status' => VisitRegistration::QUEUE_WAITING,
        ]);
    }
}
