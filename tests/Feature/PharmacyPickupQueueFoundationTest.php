<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Pembayaran;
use App\Models\PrescriptionPickupQueue;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\PharmacyPickupQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PharmacyPickupQueueFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_apoteker_role_is_managed_and_does_not_pass_other_role_groups(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Apoteker Uji', 'email' => 'apoteker@example.test', 'username' => 'apoteker-uji',
            'password' => 'password', 'password_confirmation' => 'password', 'role' => 'apoteker', 'status' => 'active',
        ]);
        $response->assertRedirect(route('admin.users.index'));
        $apoteker = User::where('email', 'apoteker@example.test')->firstOrFail();
        $this->assertSame('apoteker', $apoteker->role);
        $this->actingAs($apoteker)->get('/dokter')->assertForbidden();
        $this->actingAs($apoteker)->get('/kasir')->assertForbidden();
        $this->actingAs($apoteker)->get('/admin')->assertForbidden();
    }

    public function test_paid_prescription_creates_one_global_daily_queue_and_is_idempotent(): void
    {
        $first = $this->paidPrescription('QUEUE-A', 'DR-A');
        $second = $this->paidPrescription('QUEUE-B', 'DR-B');
        $service = app(PharmacyPickupQueueService::class);

        $queue1 = $service->ensureForPaidTransaction($first);
        $queueAgain = $service->ensureForPaidTransaction($first->refresh());
        $queue2 = $service->ensureForPaidTransaction($second);

        $this->assertSame($queue1->id_queue, $queueAgain->id_queue);
        $this->assertSame(1, $queue1->queue_number);
        $this->assertSame(2, $queue2->queue_number);
        $this->assertSame(2, PrescriptionPickupQueue::count());
        $this->assertSame(3, DB::table('pharmacy_queue_sequences')->value('next_number'));
    }

    public function test_queue_number_restarts_on_the_next_local_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-21 23:59:00', config('app.timezone')));
        $first = app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($this->paidPrescription('QUEUE-DATE-A', 'DR-DATE-A'));
        Carbon::setTestNow(Carbon::parse('2026-09-22 00:01:00', config('app.timezone')));
        $second = app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($this->paidPrescription('QUEUE-DATE-B', 'DR-DATE-B'));
        Carbon::setTestNow();

        $this->assertSame(1, $first->queue_number);
        $this->assertSame(1, $second->queue_number);
        $this->assertNotSame($first->queue_date->toDateString(), $second->queue_date->toDateString());
    }

    public function test_queue_requires_successful_customer_payment_and_prescription_lines(): void
    {
        $unpaid = $this->prescriptionTransaction('QUEUE-UNPAID');
        try {
            app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($unpaid);
            $this->fail('Unpaid transaction should not qualify.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('prescription_pickup_queues', 0);
        }

        $manual = $this->paidManualMedicine('QUEUE-MANUAL');
        $this->expectException(ValidationException::class);
        app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($manual);
    }

    public function test_unfinalized_paid_prescription_does_not_qualify(): void
    {
        $transaction = $this->paidPrescription('QUEUE-NOT-FINAL');
        $transaction->finalized_at = null;
        $transaction->save();

        $this->expectException(ValidationException::class);
        app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($transaction->refresh());
    }

    public function test_draft_eresep_cannot_qualify_as_dispensing_work(): void
    {
        $transaction = $this->paidPrescription('QUEUE-DRAFT-ERESep');
        $transaction->eResep->forceFill(['status_eresep' => 'draft'])->save();

        $this->assertFalse(app(PharmacyPickupQueueService::class)->qualifies($transaction->refresh()));
        $this->expectException(ValidationException::class);
        app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($transaction->refresh());
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
    }

    public function test_service_only_and_prescription_without_purchased_lines_do_not_qualify(): void
    {
        $serviceOnly = $this->paidService('QUEUE-SERVICE');
        $this->expectException(ValidationException::class);
        app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($serviceOnly);
    }

    public function test_settled_to_bank_is_not_required_and_mismatch_is_rejected(): void
    {
        $transaction = $this->paidPrescription('QUEUE-SETTLED', 'DR-SETTLED');
        $transaction->pembayarans()->update(['status_pembayaran' => 'settled_to_bank']);
        $queue = app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($transaction);
        $this->assertSame(1, $queue->queue_number);

        $mismatch = $this->paidPrescription('QUEUE-MISMATCH', 'DR-MISMATCH');
        $detail = $mismatch->detailTransaksis()->first();
        $other = EResep::create(['id_eresep' => 'ERSP-OTHER', 'id_pasien' => $mismatch->id_pasien, 'source' => 'internal', 'tgl_eresep' => now()->toDateString(), 'status_eresep' => 'final']);
        $detail->eResepItem()->update(['id_eresep' => $other->id_eresep]);
        $this->expectException(ValidationException::class);
        app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($mismatch->refresh());
    }

    public function test_status_transitions_are_bounded_and_timestamped(): void
    {
        $queue = app(PharmacyPickupQueueService::class)->ensureForPaidTransaction($this->paidPrescription('QUEUE-STATUS', 'DR-STATUS'));
        $queue = app(PharmacyPickupQueueService::class)->transition($queue, PrescriptionPickupQueue::STATUS_PREPARING);
        $this->assertNotNull($queue->preparing_at);
        $queue = app(PharmacyPickupQueueService::class)->transition($queue, PrescriptionPickupQueue::STATUS_READY);
        $queue = app(PharmacyPickupQueueService::class)->transition($queue, PrescriptionPickupQueue::STATUS_COMPLETED);
        $this->assertNotNull($queue->completed_at);
        $this->expectException(ValidationException::class);
        app(PharmacyPickupQueueService::class)->transition($queue, PrescriptionPickupQueue::STATUS_WAITING);
    }

    private function paidPrescription(string $suffix, string $doctor = 'DR-DEFAULT'): TransaksiPenjualan
    {
        $trx = $this->prescriptionTransaction($suffix, $doctor);
        $trx->update(['status_pembayaran' => 'paid']);
        Pembayaran::create(['id_pembayaran' => 'PB-'.$suffix, 'id_transaksi' => $trx->id_transaksi, 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 1000, 'net_amount' => 1000, 'tgl_pembayaran' => now()]);
        return $trx->refresh();
    }

    private function prescriptionTransaction(string $suffix, string $doctor = 'DR-DEFAULT'): TransaksiPenjualan
    {
        $patientId = 'PSN-'.$suffix;
        $user = User::factory()->create(['role' => 'dokter', 'status' => 'active']);
        Dokter::create(['id_dokter' => $doctor, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
        DB::table('coas')->insertOrIgnore(['kode_akun' => '411', 'nama_akun' => 'Penjualan Obat', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pasiens')->insert(['id_pasien' => $patientId, 'no_rm' => 'RM-'.$suffix, 'nama_pasien' => 'Patient '.$suffix, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'created_at' => now(), 'updated_at' => now()]);
        $item = Item::create(['id_item' => 'OBT-'.$suffix, 'nama_item' => 'Obat '.$suffix, 'tipe_item' => 'obat', 'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 20, 'is_active' => true, 'kode_akun_pendapatan' => '411']);
        $rmeId = 'RME-'.$suffix;
        DB::table('rmes')->insert(['id_rme' => $rmeId, 'id_pasien' => $patientId, 'id_dokter' => $doctor, 'tgl_kunjungan' => now()->toDateString(), 'status_rme' => 'final', 'created_at' => now(), 'updated_at' => now()]);
        $eresep = EResep::create(['id_eresep' => 'ERSP-'.$suffix, 'id_rme' => $rmeId, 'id_pasien' => $patientId, 'source' => 'internal', 'tgl_eresep' => now()->toDateString(), 'status_eresep' => 'final']);
        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $eItem = EResepItem::create(['id_eresep' => $eresep->id_eresep, 'id_item' => $item->id_item, 'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => 'tablet', 'qty' => 1]);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-'.$suffix, 'no_transaksi' => 'NO-'.$suffix, 'id_pasien' => $patientId, 'id_dokter' => $doctor, 'id_rme' => $rmeId, 'id_eresep' => $eresep->id_eresep, 'tgl_transaksi' => now()->toDateString(), 'status_pembayaran' => 'unpaid', 'total' => 1000]);
        $trx->finalized_at = now();
        $trx->save();
        DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => $item->id_item, 'eresep_item_id' => $eItem->id, 'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => 'tablet', 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => '411', 'source' => 'eresep']);
        return $trx->refresh();
    }

    private function paidManualMedicine(string $suffix): TransaksiPenjualan
    {
        $trx = $this->prescriptionTransaction($suffix, 'DR-MANUAL');
        $trx->detailTransaksis()->delete();
        DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'OBT-'.$suffix, 'nama_item_snapshot' => 'Manual', 'satuan_snapshot' => 'tablet', 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => '411', 'source' => 'manual']);
        $trx->update(['status_pembayaran' => 'paid']);
        Pembayaran::create(['id_pembayaran' => 'PB-'.$suffix, 'id_transaksi' => $trx->id_transaksi, 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 1000, 'net_amount' => 1000, 'tgl_pembayaran' => now()]);
        return $trx->refresh();
    }

    private function paidService(string $suffix): TransaksiPenjualan
    {
        $trx = $this->prescriptionTransaction($suffix);
        $trx->detailTransaksis()->delete();
        $service = Item::create(['id_item' => 'JSA-'.$suffix, 'nama_item' => 'Layanan', 'tipe_item' => 'jasa', 'satuan' => 'layanan', 'harga_default' => 1000, 'stok' => 0, 'is_active' => true, 'kode_akun_pendapatan' => '411']);
        DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => $service->id_item, 'nama_item_snapshot' => $service->nama_item, 'satuan_snapshot' => 'layanan', 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000, 'kode_akun_pendapatan' => '411', 'source' => 'manual']);
        $trx->update(['status_pembayaran' => 'paid']);
        Pembayaran::create(['id_pembayaran' => 'PB-'.$suffix, 'id_transaksi' => $trx->id_transaksi, 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 1000, 'net_amount' => 1000, 'tgl_pembayaran' => now()]);
        return $trx->refresh();
    }
}
