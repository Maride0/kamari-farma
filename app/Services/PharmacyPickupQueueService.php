<?php

namespace App\Services;

use App\Models\PharmacyQueueSequence;
use App\Models\PrescriptionPickupQueue;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PharmacyPickupQueueService
{
    public function ensureForPaidTransaction(TransaksiPenjualan|string $transaction): PrescriptionPickupQueue
    {
        return DB::transaction(function () use ($transaction) {
            $id = $transaction instanceof TransaksiPenjualan
                ? $transaction->getKey()
                : $transaction;
            $trx = TransaksiPenjualan::with(['detailTransaksis.item', 'detailTransaksis.eResepItem.eresep'])
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = PrescriptionPickupQueue::where('id_transaksi', $trx->id_transaksi)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing->refresh();
            }

            $this->assertEligible($trx);
            $now = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'));
            $queueDate = $now->toDateString();
            $queueNumber = $this->nextNumber($queueDate);

            $queue = PrescriptionPickupQueue::create([
                'id_queue' => $this->generateId(),
                'id_transaksi' => $trx->id_transaksi,
                'id_eresep' => $trx->id_eresep,
                'queue_date' => $queueDate,
                'queue_number' => $queueNumber,
                'queued_at' => $now,
                'status' => PrescriptionPickupQueue::STATUS_WAITING,
            ]);

            return $queue->refresh();
        });
    }

    public function qualifies(TransaksiPenjualan $transaction): bool
    {
        $transaction->loadMissing(['detailTransaksis.item', 'detailTransaksis.eResepItem.eresep']);

        return $transaction->finalized_at !== null
            && $this->isPaid($transaction)
            && $this->hasFinalPrescriptionDetails($transaction);
    }

    public function transition(PrescriptionPickupQueue|string $queue, string $status, ?int $actorId = null): PrescriptionPickupQueue
    {
        return DB::transaction(function () use ($queue, $status, $actorId) {
            $locked = PrescriptionPickupQueue::whereKey($queue instanceof PrescriptionPickupQueue ? $queue->getKey() : $queue)
                ->lockForUpdate()
                ->firstOrFail();
            $allowed = [
                PrescriptionPickupQueue::STATUS_WAITING => [PrescriptionPickupQueue::STATUS_PREPARING, PrescriptionPickupQueue::STATUS_CANCELLED],
                PrescriptionPickupQueue::STATUS_PREPARING => [PrescriptionPickupQueue::STATUS_READY, PrescriptionPickupQueue::STATUS_CANCELLED],
                PrescriptionPickupQueue::STATUS_READY => [PrescriptionPickupQueue::STATUS_COMPLETED, PrescriptionPickupQueue::STATUS_CANCELLED],
                PrescriptionPickupQueue::STATUS_COMPLETED => [],
                PrescriptionPickupQueue::STATUS_CANCELLED => [],
            ];
            if (! in_array($status, $allowed[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'Perubahan status antrean obat tidak valid.']);
            }
            if ($actorId !== null && ! User::whereKey($actorId)->where('role', User::ROLE_APOTEKER)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['status' => 'Aktor antrean tidak memiliki kewenangan apoteker.']);
            }

            $locked->status = $status;
            $now = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'));
            if ($status === PrescriptionPickupQueue::STATUS_PREPARING) $locked->preparing_at ??= $now;
            if ($status === PrescriptionPickupQueue::STATUS_READY) $locked->ready_at ??= $now;
            if ($status === PrescriptionPickupQueue::STATUS_COMPLETED) $locked->completed_at ??= $now;
            if ($status === PrescriptionPickupQueue::STATUS_CANCELLED) $locked->cancelled_at ??= $now;
            if ($status === PrescriptionPickupQueue::STATUS_PREPARING && $actorId !== null) $locked->preparing_by ??= $actorId;
            if ($status === PrescriptionPickupQueue::STATUS_COMPLETED && $actorId !== null) $locked->completed_by ??= $actorId;
            $locked->save();

            return $locked->refresh();
        });
    }

    private function assertEligible(TransaksiPenjualan $trx): void
    {
        if ($trx->finalized_at === null) {
            throw ValidationException::withMessages(['transaction' => 'Transaksi belum difinalisasi.']);
        }
        if ($trx->status_pembayaran !== 'paid') {
            throw ValidationException::withMessages(['transaction' => 'Transaksi belum dibayar.']);
        }
        if (! $this->isPaid($trx)) {
            throw ValidationException::withMessages(['transaction' => 'Pembayaran customer belum berhasil.']);
        }
        if (! $this->hasFinalPrescriptionDetails($trx)) {
            throw ValidationException::withMessages(['transaction' => 'Transaksi tidak memiliki obat resep yang perlu disiapkan.']);
        }
    }

    private function isPaid(TransaksiPenjualan $trx): bool
    {
        return $trx->status_pembayaran === 'paid'
            && $trx->pembayarans()->whereIn('status_pembayaran', ['paid_by_customer', 'settled_to_bank'])->exists();
    }

    private function prescriptionDetails(TransaksiPenjualan $trx)
    {
        return $trx->detailTransaksis->filter(fn ($detail) =>
            $detail->source === 'eresep'
            && $detail->eresep_item_id !== null
            && $detail->item?->tipe_item === 'obat'
        );
    }

    private function hasFinalPrescriptionDetails(TransaksiPenjualan $trx): bool
    {
        $details = $this->prescriptionDetails($trx);
        if ($details->isEmpty()) {
            return false;
        }

        return $details->every(function ($detail) use ($trx) {
            $eresep = $detail->eResepItem?->eresep()->first();

            return $eresep?->id_eresep === $trx->id_eresep
                && $eresep->id_pasien === $trx->id_pasien
                && ($trx->id_rme === null || $eresep->id_rme === $trx->id_rme)
                && $eresep->status_eresep === 'final';
        });
    }

    private function nextNumber(string $queueDate): int
    {
        DB::table('pharmacy_queue_sequences')->insertOrIgnore([
            'queue_date' => $queueDate,
            'next_number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sequence = PharmacyQueueSequence::whereKey($queueDate)->lockForUpdate()->firstOrFail();
        $number = (int) $sequence->next_number;
        $sequence->next_number = $number + 1;
        $sequence->save();

        return $number;
    }

    private function generateId(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = 'PHQ'.now()->format('ymdHis').Str::upper(Str::random(6));
            if (! PrescriptionPickupQueue::whereKey($id)->exists()) return $id;
        }
        throw new \RuntimeException('Gagal membuat ID antrean obat unik.');
    }
}
