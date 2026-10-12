<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class GeneralJournalOrderingService
{
    public function groups(Builder $filteredEntries): QueryBuilder
    {
        $groups = (clone $filteredEntries)
            ->select('ref_type', 'ref_id', DB::raw('MAX(tgl_jurnal) as last_date'))
            ->groupBy('ref_type', 'ref_id');
        // Locate the original posting independently of account/search filters.
        // A correction may append children, but cannot replace this first row.
        $originals = DB::table('jurnal_entries')->select('ref_type', 'ref_id')
            ->selectRaw('MIN(id) as first_id')->groupBy('ref_type', 'ref_id');

        return DB::query()->fromSub($groups->toBase(), 'journal_groups')
            ->leftJoinSub($originals, 'journal_originals', function ($join) {
                $join->whereRaw('(journal_originals.ref_type = journal_groups.ref_type OR (journal_originals.ref_type IS NULL AND journal_groups.ref_type IS NULL))')
                    ->whereRaw('(journal_originals.ref_id = journal_groups.ref_id OR (journal_originals.ref_id IS NULL AND journal_groups.ref_id IS NULL))');
            })
            ->leftJoin('jurnal_entries as original_posting', 'original_posting.id', '=', 'journal_originals.first_id')
            ->leftJoin('pembayarans as journal_payment', function ($join) {
                $join->on('journal_payment.id_pembayaran', '=', 'journal_groups.ref_id')
                    ->where('journal_groups.ref_type', 'payment');
            })
            ->leftJoin('transaksi_penjualans as journal_transaction', function ($join) {
                $join->on(function ($source) {
                    $source->on('journal_transaction.id_transaksi', '=', 'journal_payment.id_transaksi')
                        ->orOn(function ($legacy) {
                            $legacy->on('journal_transaction.id_transaksi', '=', 'journal_groups.ref_id')
                                ->where('journal_groups.ref_type', 'revenue');
                        });
                });
            })
            ->select('journal_groups.*')
            ->orderByDesc('journal_groups.last_date')
            // Sales use successful-payment/finalization chronology. Events with
            // no lifecycle source retain their original posting chronology.
            ->orderByRaw('COALESCE(journal_payment.tgl_pembayaran, journal_transaction.finalized_at, journal_payment.created_at, journal_transaction.created_at, original_posting.created_at, journal_groups.last_date) DESC')
            ->orderByDesc('journal_transaction.id_transaksi')
            ->orderByDesc('journal_payment.id_pembayaran')
            ->orderByDesc('journal_originals.first_id')
            ->orderByDesc('journal_groups.ref_type')
            ->orderByDesc('journal_groups.ref_id');
    }
}
