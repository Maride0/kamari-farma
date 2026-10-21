<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\PrescriptionPickupQueue;
use App\Models\TransaksiPenjualan;
use App\Services\MidtransWebhookService;
use App\Services\PaymentJournalService;
use App\Services\PaymentService;
use App\Services\PharmacyPickupQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PharmacyPickupQueuePaymentIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ProvidesCashTender;

    public function test_cash_payment_creates_and_reuses_one_queue(): void
    {
        $trx = $this->qualifyingTransaction('CASH');
        $this->fakeJournals();

        app(PaymentService::class)->payCash($trx->id_transaksi, $this->cashTenderFor($trx->id_transaksi));
        $first = PrescriptionPickupQueue::firstOrFail();
        app(PaymentService::class)->payCash($trx->id_transaksi, $this->cashTenderFor($trx->id_transaksi));

        $this->assertSame(1, PrescriptionPickupQueue::count());
        $this->assertSame($first->id_queue, PrescriptionPickupQueue::first()->id_queue);
        $this->assertSame(1, PrescriptionPickupQueue::first()->queue_number);
    }

    public function test_successful_qris_webhook_creates_one_queue_and_duplicate_is_idempotent(): void
    {
        $trx = $this->qualifyingTransaction('QRIS');
        $payment = Pembayaran::create([
            'id_pembayaran' => 'PB-QRIS', 'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid',
            'gross_amount' => 1000, 'net_amount' => 1000, 'order_id' => 'ORDER-QRIS',
        ]);
        $this->fakeJournals();
        $payload = [
            'order_id' => 'ORDER-QRIS', 'transaction_status' => 'settlement',
            'gross_amount' => '1000', 'transaction_id' => 'MID-QRIS',
            'settlement_time' => '2026-09-22 10:00:00',
        ];

        app(MidtransWebhookService::class)->handle($payload);
        app(MidtransWebhookService::class)->handle($payload);

        $this->assertSame('paid', $trx->refresh()->status_pembayaran);
        $this->assertSame('paid_by_customer', $payment->refresh()->status_pembayaran);
        $this->assertSame(1, PrescriptionPickupQueue::count());
    }

    public function test_nonqualifying_cash_payment_succeeds_without_queue(): void
    {
        $trx = $this->qualifyingTransaction('SERVICE');
        $trx->detailTransaksis()->delete();
        $service = Item::create([
            'id_item' => 'JSA-SERVICE', 'nama_item' => 'Konsultasi', 'tipe_item' => 'jasa',
            'satuan' => 'layanan', 'harga_default' => 1000, 'stok' => 0, 'is_active' => true,
            'kode_akun_pendapatan' => '411',
        ]);
        DetailTransaksi::create([
            'id_transaksi' => $trx->id_transaksi, 'id_item' => $service->id_item,
            'nama_item_snapshot' => $service->nama_item, 'satuan_snapshot' => 'layanan',
            'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000,
            'kode_akun_pendapatan' => '411', 'source' => 'manual',
        ]);
        $this->fakeJournals();

        app(PaymentService::class)->payCash($trx->id_transaksi, $this->cashTenderFor($trx->id_transaksi));

        $this->assertSame('paid', $trx->refresh()->status_pembayaran);
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
    }

    public function test_historical_paid_transaction_without_queue_is_repaired_by_success_reconciliation(): void
    {
        $trx = $this->qualifyingTransaction('REPAIR');
        $trx->update(['status_pembayaran' => 'paid']);
        Pembayaran::create([
            'id_pembayaran' => 'PB-REPAIR', 'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer',
            'gross_amount' => 1000, 'net_amount' => 1000, 'tgl_pembayaran' => now(),
        ]);
        $this->fakeJournals();

        app(PaymentService::class)->ensurePharmacyQueueIfEligible($trx->refresh());

        $this->assertSame(1, PrescriptionPickupQueue::count());
    }

    public function test_qris_recovery_reconciles_an_already_paid_transaction_without_queue(): void
    {
        $trx = $this->qualifyingTransaction('RECOVERY');
        $trx->update(['status_pembayaran' => 'paid']);
        Pembayaran::create([
            'id_pembayaran' => 'PB-RECOVERY', 'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => 'qris', 'status_pembayaran' => 'paid_by_customer',
            'gross_amount' => 1000, 'net_amount' => 1000, 'order_id' => 'ORDER-RECOVERY',
        ]);
        $this->fakeJournals();

        app(PaymentService::class)->syncQrisStatus($trx->id_transaksi);

        $this->assertSame(1, PrescriptionPickupQueue::count());
    }

    public function test_unexpected_queue_failure_rolls_back_cash_payment(): void
    {
        $trx = $this->qualifyingTransaction('ROLLBACK');
        $this->fakeJournalsThatFailAfterWriting('postCustomerPayment');
        $queue = Mockery::mock(PharmacyPickupQueueService::class);
        $queue->shouldReceive('qualifies')->andReturn(true);
        $queue->shouldReceive('ensureForPaidTransaction')->andThrow(new RuntimeException('queue failure'));
        $this->app->instance(PharmacyPickupQueueService::class, $queue);

        try {
            app(PaymentService::class)->payCash($trx->id_transaksi, $this->cashTenderFor($trx->id_transaksi));
            $this->fail('Expected queue failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('queue failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertSame('unpaid', $trx->refresh()->status_pembayaran);
    }

    public function test_unexpected_queue_failure_rolls_back_qris_success(): void
    {
        $trx = $this->qualifyingTransaction('QRIS-ROLLBACK');
        $payment = Pembayaran::create([
            'id_pembayaran' => 'PB-QRIS-ROLLBACK', 'id_transaksi' => $trx->id_transaksi,
            'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid',
            'gross_amount' => 1000, 'net_amount' => 1000, 'order_id' => 'ORDER-QRIS-ROLLBACK',
        ]);
        $this->fakeJournalsThatFailAfterWriting('postQrisSettlement');
        $queue = Mockery::mock(PharmacyPickupQueueService::class);
        $queue->shouldReceive('qualifies')->andReturn(true);
        $queue->shouldReceive('ensureForPaidTransaction')->andThrow(new RuntimeException('queue failure'));
        $this->app->instance(PharmacyPickupQueueService::class, $queue);

        try {
            app(MidtransWebhookService::class)->handle([
                'order_id' => 'ORDER-QRIS-ROLLBACK', 'transaction_status' => 'settlement',
                'gross_amount' => '1000', 'transaction_id' => 'MID-QRIS-ROLLBACK',
            ]);
            $this->fail('Expected queue failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('queue failure', $exception->getMessage());
        }

        $this->assertSame('unpaid', $trx->refresh()->status_pembayaran);
        $this->assertSame('unpaid', $payment->refresh()->status_pembayaran);
        $this->assertDatabaseCount('jurnal_entries', 0);
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
    }

    private function fakeJournals(): void
    {
        $journal = Mockery::mock(PaymentJournalService::class);
        $journal->shouldReceive('postCustomerPayment')->andReturn(collect());
        $journal->shouldReceive('postQrisSettlement')->andReturn(collect());
        $this->app->instance(PaymentJournalService::class, $journal);
    }

    private function fakeJournalsThatFailAfterWriting(string $method): void
    {
        $journal = Mockery::mock(PaymentJournalService::class);
        $journal->shouldReceive($method)->andReturnUsing(function () {
            JurnalEntry::create([
                'tgl_jurnal' => now()->toDateString(), 'ref_type' => 'payment',
                'ref_id' => 'ROLLBACK-TEST', 'kode_akun' => '411',
                'posisi_dr_cr' => 'D', 'nominal' => 1000,
            ]);
            throw new RuntimeException('queue failure');
        });
        $this->app->instance(PaymentJournalService::class, $journal);
    }

    private function qualifyingTransaction(string $suffix): TransaksiPenjualan
    {
        DB::table('coas')->insertOrIgnore([
            'kode_akun' => '411', 'nama_akun' => 'Penjualan Obat',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $patient = 'PSN-P2-'.$suffix;
        DB::table('pasiens')->insert([
            'id_pasien' => $patient, 'no_rm' => 'RM-P2-'.$suffix,
            'nama_pasien' => 'Patient '.$suffix, 'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $item = Item::create([
            'id_item' => 'OBT-P2-'.$suffix, 'nama_item' => 'Obat '.$suffix,
            'tipe_item' => 'obat', 'satuan' => 'tablet', 'harga_default' => 1000,
            'stok' => 20, 'is_active' => true, 'kode_akun_pendapatan' => '411',
        ]);
        $doctor = \App\Models\Dokter::create(['id_dokter' => 'DR-P2-'.$suffix, 'user_id' => \App\Models\User::factory()->create(['role' => 'dokter'])->id]);
        $rme = 'RME-P2-'.$suffix;
        DB::table('rmes')->insert([
            'id_rme' => $rme, 'id_dokter' => $doctor->id_dokter, 'id_pasien' => $patient, 'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => 'final', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $eresep = EResep::create([
            'id_eresep' => 'ERSP-P2-'.$suffix, 'id_rme' => $rme, 'id_pasien' => $patient,
            'source' => 'internal', 'tgl_eresep' => now()->toDateString(),
        ]);
        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $eItem = EResepItem::create([
            'id_eresep' => $eresep->id_eresep, 'id_item' => $item->id_item,
            'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => 'tablet', 'qty' => 1,
        ]);
        $trx = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-P2-'.$suffix, 'no_transaksi' => 'NO-P2-'.$suffix,
            'id_dokter' => $doctor->id_dokter, 'id_pasien' => $patient, 'id_rme' => $rme, 'id_eresep' => $eresep->id_eresep,
            'tgl_transaksi' => now()->toDateString(), 'status_pembayaran' => 'unpaid', 'total' => 1000,
        ]);
        $trx->forceFill(['finalized_at' => now()])->save();
        DetailTransaksi::create([
            'id_transaksi' => $trx->id_transaksi, 'id_item' => $item->id_item,
            'eresep_item_id' => $eItem->id, 'nama_item_snapshot' => $item->nama_item,
            'satuan_snapshot' => 'tablet', 'qty' => 1, 'harga_satuan' => 1000,
            'subtotal' => 1000, 'kode_akun_pendapatan' => '411', 'source' => 'eresep',
        ]);

        return $trx->refresh();
    }
}
