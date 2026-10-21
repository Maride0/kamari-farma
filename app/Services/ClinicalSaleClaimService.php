<?php

namespace App\Services;

use App\Models\EResep;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/** A clinical source is the mutex; existing transaction links are the claim record. */
class ClinicalSaleClaimService
{
    public const PAID = ['paid_by_customer', 'settled_to_bank', 'settlement', 'capture', 'paid', 'settled'];

    /** Parent before cart before payment/item locks. Must run inside a DB transaction. */
    public function lockTransaction(string $id, ?string $rmeId = null, ?string $prescriptionId = null): TransaksiPenjualan
    {
        $hint = TransaksiPenjualan::findOrFail($id);
        $this->lockSources(array_filter([$hint->id_rme, $rmeId]), array_filter([$hint->id_eresep, $prescriptionId]));
        $trx = TransaksiPenjualan::whereKey($id)->lockForUpdate()->firstOrFail();
        if ($trx->id_rme !== $hint->id_rme || $trx->id_eresep !== $hint->id_eresep) {
            throw new RuntimeException('Identitas transaksi berubah. Muat ulang transaksi sebelum melanjutkan.');
        }

        return $trx;
    }

    public function lockSources(array $rmeIds, array $prescriptionIds = []): void
    {
        $prescriptions = EResep::whereIn('id_eresep', $prescriptionIds)->get();
        $rmeIds = array_unique(array_merge($rmeIds, $prescriptions->pluck('id_rme')->filter()->all()));
        Rme::whereIn('id_rme', $rmeIds)->orderBy('id_rme')->lockForUpdate()->get();
        EResep::whereIn('id_eresep', $prescriptionIds)->orderBy('id_eresep')->lockForUpdate()->get();
    }

    /** Success wins; then irreversible/in-flight processing; then oldest draft + PK. */
    public function assertOwner(TransaksiPenjualan $trx, ?string $rmeId = null, ?string $prescriptionId = null): void
    {
        $prescriptionId ??= $trx->id_eresep;
        $rmeId ??= $trx->id_rme ?: ($prescriptionId ? EResep::findOrFail($prescriptionId)->id_rme : null);
        if (! $rmeId && ! $prescriptionId) {
            return;
        }
        $owner = $this->owner($rmeId, $prescriptionId);
        if ($owner && $owner->id_transaksi !== $trx->id_transaksi) {
            throw new RuntimeException('Kunjungan/e-Resep sudah digunakan atau dibayar pada transaksi lain. Lanjutkan transaksi pemilik atau batalkan draft pemilik terlebih dahulu.');
        }
    }

    public function owner(?string $rmeId, ?string $prescriptionId = null): ?TransaksiPenjualan
    {
        if (! $rmeId && ! $prescriptionId) {
            return null;
        }
        $this->lockSources(array_filter([$rmeId]), array_filter([$prescriptionId]));
        $rows = TransaksiPenjualan::where(function ($q) use ($rmeId, $prescriptionId) {
            if ($rmeId) {
                $q->where('id_rme', $rmeId)->orWhereIn('id_eresep', EResep::where('id_rme', $rmeId)->select('id_eresep'));
            }
            if ($prescriptionId) {
                $q->orWhere('id_eresep', $prescriptionId);
            }
        })->orderBy('id_transaksi')->lockForUpdate()->get();
        $ranked = [];
        foreach ($rows as $row) {
            $payments = $row->pembayarans()->lockForUpdate()->get();
            $paid = $row->status_pembayaran === 'paid' || $payments->contains(fn ($p) => in_array($p->status_pembayaran, self::PAID, true));
            $posted = $this->hasJournal($row);
            $processing = $row->finalized_at !== null || $posted || $payments->contains(fn ($p) => ! in_array(Pembayaran::normalizeQrisStatus($p->status_pembayaran), Pembayaran::QRIS_TERMINAL, true));
            if ($row->status_pembayaran === 'cancelled' && ! $paid && ! $processing) {
                continue;
            }
            $ranked[] = ['id' => $row->id_transaksi, 'rank' => $paid ? 0 : ($processing ? 1 : 2), 'created' => (string) $row->created_at];
        }
        usort($ranked, fn ($a, $b) => [$a['rank'], $a['created'], $a['id']] <=> [$b['rank'], $b['created'], $b['id']]);

        return $ranked ? $rows->firstWhere('id_transaksi', $ranked[0]['id']) : null;
    }

    public function canRebind(TransaksiPenjualan $trx): bool
    {
        return $trx->status_pembayaran === 'unpaid' && $trx->finalized_at === null
            && ! $trx->detailTransaksis()->exists() && ! $trx->pembayarans()->exists()
            && ! $trx->racikanPosGroups()->exists() && ! $trx->pharmacyQueue()->exists()
            && ! $this->hasJournal($trx) && ! $trx->invoiceNumber()
            && (int) $trx->subtotal === 0 && (int) $trx->total === 0;
    }

    public function assertCancellable(TransaksiPenjualan $trx): void
    {
        $payments = $trx->pembayarans()->lockForUpdate()->get();
        if ($trx->status_pembayaran !== 'unpaid' || $trx->finalized_at !== null || $this->hasJournal($trx)
            || $trx->invoiceNumber() || $trx->pharmacyQueue()->exists()
            || $payments->contains(fn ($p) => ! in_array(Pembayaran::normalizeQrisStatus($p->status_pembayaran), Pembayaran::QRIS_TERMINAL, true))) {
            throw new RuntimeException('Transaksi telah diproses atau memiliki pembayaran aktif/berhasil dan tidak dapat dibatalkan.');
        }
    }

    private function hasJournal(TransaksiPenjualan $trx): bool
    {
        return JurnalEntry::where(function ($q) use ($trx) {
            $q->where('ref_id', $trx->id_transaksi)->orWhereIn('ref_id', $trx->pembayarans()->select('id_pembayaran'));
        })->lockForUpdate()->get()->isNotEmpty();
    }

    /** Read-only selection surfaces use the same clinical identity, including RX-only legacy headers. */
    public function availableVisits(Builder $query): Builder
    {
        return $query->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('transaksi_penjualans as claims')
                ->where(function ($q) {
                    $q->whereColumn('claims.id_rme', 'rmes.id_rme')
                        ->orWhereIn('claims.id_eresep', EResep::select('id_eresep')->whereColumn('e_reseps.id_rme', 'rmes.id_rme'));
                });
            $this->reserved($q);
        });
    }

    public function availablePrescriptions(Builder $query): Builder
    {
        return $query->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('transaksi_penjualans as claims')->where(function ($q) {
                $q->whereColumn('claims.id_eresep', 'e_reseps.id_eresep')->orWhereColumn('claims.id_rme', 'e_reseps.id_rme')
                    ->orWhereIn('claims.id_eresep', EResep::from('e_reseps as related_rx')->select('related_rx.id_eresep')->whereColumn('related_rx.id_rme', 'e_reseps.id_rme'));
            });
            $this->reserved($q);
        });
    }

    private function reserved($query): void
    {
        $query->where(function ($q) {
            $q->where('claims.status_pembayaran', '!=', 'cancelled')->orWhereNotNull('claims.finalized_at')
                ->orWhereExists(fn ($p) => $p->selectRaw('1')->from('pembayarans')->whereColumn('pembayarans.id_transaksi', 'claims.id_transaksi')
                    ->whereNotIn('status_pembayaran', ['expired', 'failed', 'expire', 'cancel', 'cancelled', 'deny', 'failure']))
                ->orWhereExists(fn ($j) => $j->selectRaw('1')->from('jurnal_entries')->where(fn ($refs) => $refs->whereColumn('ref_id', 'claims.id_transaksi')->orWhereIn('ref_id',
                    Pembayaran::select('id_pembayaran')->whereColumn('pembayarans.id_transaksi', 'claims.id_transaksi'))));
        });
    }
}
