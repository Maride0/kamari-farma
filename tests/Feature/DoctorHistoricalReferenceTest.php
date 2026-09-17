<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorHistoricalReferenceTest extends TestCase
{
    use RefreshDatabase;

    public static function references(): array
    {
        return [['rme'], ['transaction'], ['fee']];
    }

    #[DataProvider('references')]
    public function test_referenced_doctor_and_user_cannot_be_deleted_and_can_be_deactivated(string $type): void
    {
        $doctor = $this->doctor();
        $this->reference($doctor, $type);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin);
        $this->delete(route('admin.dokter.destroy', $doctor))->assertSessionHasErrors('dokter');
        $this->delete(route('admin.users.destroy', $doctor->user))->assertSessionHasErrors('dokter');
        $this->assertDatabaseHas('dokters', ['id_dokter' => $doctor->id_dokter]);
        $this->assertDatabaseHas('users', ['id' => $doctor->user_id]);
        if ($type === 'rme') {
            $this->assertDatabaseHas('rmes', ['id_dokter' => $doctor->id_dokter]);
        } elseif ($type === 'transaction') {
            $this->assertDatabaseHas('transaksi_penjualans', ['id_dokter' => $doctor->id_dokter]);
        } else {
            $this->assertDatabaseHas('jurnal_entries', ['assignment' => 'doctor_id:'.$doctor->id_dokter]);
        }

        $user = $doctor->user;
        $this->put(route('admin.users.update', $user), [
            'name' => $user->name, 'email' => $user->email, 'role' => 'dokter', 'status' => 'inactive',
        ])->assertSessionHasNoErrors();
        $this->assertSame('inactive', $user->refresh()->status);
        $this->assertSame($doctor->id_dokter, $user->dokter->id_dokter);
    }

    public function test_referenced_doctor_cannot_be_reassigned_to_another_user(): void
    {
        $doctor = $this->doctor();
        $this->reference($doctor, 'rme');
        $other = User::factory()->create(['role' => 'dokter', 'status' => 'active']);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']))
            ->put(route('admin.dokter.update', $doctor), ['user_id' => $other->id, 'spesialisasi' => 'umum'])
            ->assertSessionHasErrors('dokter');
        $this->assertNotSame($other->id, $doctor->refresh()->user_id);
    }

    public function test_self_deletion_is_rejected_before_logging_out_a_referenced_doctor(): void
    {
        $doctor = $this->doctor();
        $this->reference($doctor, 'rme');
        $this->actingAs($doctor->user)->from(route('profile.edit'))
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrorsIn('userDeletion', 'dokter');
        $response = $this->get(route('profile.edit'))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $forms = $xpath->query('//form[@action="'.route('profile.destroy').'" and .//input[@value="delete"]]');
        $this->assertCount(1, $forms);
        $this->assertStringContainsString('Dokter memiliki riwayat klinis atau transaksi dan tidak dapat dihapus', $forms->item(0)->textContent);
        $modal = $xpath->query('ancestor::div[@x-show="show" and @x-data]', $forms->item(0))->item(0);
        $this->assertNotNull($modal);
        $this->assertStringContainsString('show: true', $modal->getAttribute('x-data'));
        $this->assertSame('display: block;', $modal->getAttribute('style'));
        $this->assertAuthenticatedAs($doctor->user);
        $this->assertDatabaseHas('dokters', ['id_dokter' => $doctor->id_dokter]);
    }

    public function test_unreferenced_doctor_can_still_be_deleted(): void
    {
        $doctor = $this->doctor();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']))
            ->delete(route('admin.dokter.destroy', $doctor))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('dokters', ['id_dokter' => $doctor->id_dokter]);
    }

    public function test_database_prevents_cascading_user_deletion_from_erasing_doctor_attribution(): void
    {
        $doctor = $this->doctor();
        $this->reference($doctor, 'rme');
        try {
            DB::table('users')->where('id', $doctor->user_id)->delete();
            $this->fail('Foreign key must protect historical doctor attribution.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY', $exception->getMessage());
        }
        $this->assertDatabaseHas('rmes', ['id_dokter' => $doctor->id_dokter]);
    }

    private function doctor(): Dokter
    {
        return Dokter::create([
            'id_dokter' => 'DR-HISTORY',
            'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function reference(Dokter $doctor, string $type): void
    {
        if ($type === 'rme') {
            $patient = Pasien::create(['id_pasien' => 'P-HISTORY', 'no_rm' => 'RM-HISTORY',
                'nama_pasien' => 'Patient', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
            Rme::create(['id_rme' => 'RME-HISTORY', 'id_pasien' => $patient->id_pasien,
                'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => now()->toDateString(), 'status_rme' => 'draft']);
        } elseif ($type === 'transaction') {
            TransaksiPenjualan::create(['id_transaksi' => 'TRX-HISTORY', 'no_transaksi' => 'TRX-HISTORY',
                'id_dokter' => $doctor->id_dokter, 'tgl_transaksi' => now()->toDateString(), 'status_pembayaran' => 'unpaid']);
        } else {
            Coa::create(['kode_akun' => '212', 'nama_akun' => 'Utang Jasa Dokter']);
            JurnalEntry::create(['tgl_jurnal' => now()->toDateString(), 'ref_type' => 'doctor_fee_settlement',
                'ref_id' => 'LEGACY-FEE', 'assignment' => 'doctor_id:'.$doctor->id_dokter,
                'kode_akun' => '212', 'posisi_dr_cr' => 'D', 'nominal' => 100]);
        }
    }
}
