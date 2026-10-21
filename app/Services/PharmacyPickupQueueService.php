<?php

namespace App\Services;

use App\Models\PharmacyQueueSequence;
use App\Models\PrescriptionPickupQueue;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PharmacyPickupQueueService
{
    public function ensureForPaidTransaction(TransaksiPenjualan|string $transaction): PrescriptionPickupQueue
    {
        return DB::transaction(function () use ($transaction) {
            $id = $transaction instanceof TransaksiPenjualan
                ? $transaction->getKey()
                : $transaction;
            $trx = TransaksiPenjualan::with(['detailTransaksis.item', 'detailTransaksis.eResepItem.eresep', 'detailTransaksis.racikanIngredient.racikan.eresep'])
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
        $transaction->loadMissing(['detailTransaksis.item', 'detailTransaksis.eResepItem.eresep', 'detailTransaksis.racikanIngredient.racikan.eresep']);

        return $transaction->finalized_at !== null
            && $this->isPaid($transaction)
            && $this->hasFinalPrescriptionDetails($transaction);
    }

    public function transition(PrescriptionPickupQueue|string $queue, string $status, ?int $actorId = null): PrescriptionPickupQueue
    {
        return DB::transaction(function () use ($queue, $status, $actorId) {
            $queueId = $queue instanceof PrescriptionPickupQueue ? $queue->getKey() : $queue;
            $transactionId = PrescriptionPickupQueue::whereKey($queueId)->value('id_transaksi');
            $trx = TransaksiPenjualan::whereKey($transactionId)->lockForUpdate()->firstOrFail();
            $locked = PrescriptionPickupQueue::whereKey($queueId)->lockForUpdate()->firstOrFail();
            $locked->setRelation('transaksi', $trx);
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

            $trx = $locked->transaksi;
            if ($status !== PrescriptionPickupQueue::STATUS_CANCELLED
                && ($trx === null || $locked->id_eresep !== $trx->id_eresep || ! $this->qualifies($trx))) {
                throw ValidationException::withMessages(['status' => 'Data obat yang harus disiapkan tidak dapat ditemukan atau tidak sesuai dengan resep transaksi.']);
            }

            $locked->status = $status;
            $now = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'));
            if ($status === PrescriptionPickupQueue::STATUS_PREPARING) {
                $locked->preparing_at ??= $now;
            }
            if ($status === PrescriptionPickupQueue::STATUS_READY) {
                $locked->ready_at ??= $now;
            }
            if ($status === PrescriptionPickupQueue::STATUS_COMPLETED) {
                $locked->completed_at ??= $now;
            }
            if ($status === PrescriptionPickupQueue::STATUS_CANCELLED) {
                $locked->cancelled_at ??= $now;
            }
            if ($status === PrescriptionPickupQueue::STATUS_PREPARING && $actorId !== null) {
                $locked->preparing_by ??= $actorId;
            }
            if ($status === PrescriptionPickupQueue::STATUS_COMPLETED && $actorId !== null) {
                $locked->completed_by ??= $actorId;
            }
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

    public function medicineDetails(TransaksiPenjualan $trx)
    {
        $trx->loadMissing(['detailTransaksis.item', 'detailTransaksis.eResepItem.eresep', 'detailTransaksis.racikanIngredient.racikan.eresep']);

        return $trx->detailTransaksis->filter(function ($detail) {
            if ($detail->source !== 'eresep' || $detail->qty < 1) {
                return false;
            }
            if ($detail->racikan_component_type === 'ingredient') {
                return $detail->e_resep_racikan_ingredient_id !== null
                    && $detail->eresep_item_id === null
                    && $detail->e_resep_racikan_id === null
                    && ($detail->item_type_snapshot ?? $detail->item?->tipe_item) === 'obat';
            }

            return $detail->racikan_component_type === null
                && $detail->e_resep_racikan_ingredient_id === null
                && $detail->eresep_item_id !== null
                && $detail->item?->tipe_item === 'obat';
        });
    }

    public function purchasedDetails(TransaksiPenjualan $trx)
    {
        return $this->medicineDetails($trx)->filter(fn ($detail) => $this->validSource($detail, $trx));
    }

    public function clinicalBatchUsage($ingredient): ?string
    {
        try {
            if ($ingredient->isStructuredDose()) {
                app(RacikanDoseCalculator::class)->validateSnapshot($ingredient);

                return (string) app(RacikanDoseCalculator::class)->batch($ingredient->dose_value, $ingredient->strength_value_snapshot, $ingredient->racikan->qty_hasil)
                    ->toScale(RacikanDoseCalculator::BATCH_DISPLAY_SCALE, \Brick\Math\RoundingMode::HALF_UP)->stripTrailingZeros();
            }

            return (string) \Brick\Math\BigDecimal::of($ingredient->qty)
                ->multipliedBy($ingredient->racikan->qty_hasil)->stripTrailingZeros();
        } catch (\Throwable) {
            return null;
        }
    }

    private function validSource($detail, TransaksiPenjualan $trx): bool
    {
        $source = $detail->racikan_component_type === 'ingredient' ? $detail->racikanIngredient : $detail->eResepItem;
        $eresep = $detail->racikan_component_type === 'ingredient' ? $source?->racikan?->eresep : $source?->eresep;

        return $source !== null && $eresep !== null && $source->id_item === $detail->id_item
            && $eresep?->id_eresep === $trx->id_eresep
            && $eresep->id_pasien === $trx->id_pasien
            && ($trx->id_rme === null || $eresep->id_rme === $trx->id_rme)
            && $eresep->status_eresep === 'final';
    }

    private function hasFinalPrescriptionDetails(TransaksiPenjualan $trx): bool
    {
        $details = $this->medicineDetails($trx);

        return $details->isNotEmpty() && $details->every(fn ($detail) => $this->validSource($detail, $trx));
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
            if (! PrescriptionPickupQueue::whereKey($id)->exists()) {
                return $id;
            }
        }
        throw new \RuntimeException('Gagal membuat ID antrean obat unik.');
    }
}
