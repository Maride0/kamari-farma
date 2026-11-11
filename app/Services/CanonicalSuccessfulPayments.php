<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Latest successful attempt globally, before report date/method/search filters. */
class CanonicalSuccessfulPayments
{
    public function query(): Builder
    {
        return DB::table('pembayarans as p')
            ->whereNotNull('p.tgl_pembayaran')
            ->where(function ($successful): void {
                $successful->where(function ($cash): void {
                    $cash->where('p.metode_pembayaran', 'cash')
                        ->where('p.status_pembayaran', 'paid_by_customer');
                })->orWhere(function ($qris): void {
                    $qris->where('p.metode_pembayaran', 'qris')
                        ->whereIn('p.status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                });
            })
            ->whereNotExists(function ($newer): void {
                $newer->selectRaw('1')
                    ->from('pembayarans as newer')
                    ->whereColumn('newer.id_transaksi', 'p.id_transaksi')
                    ->whereNotNull('newer.tgl_pembayaran')
                    ->where(function ($successful): void {
                        $successful->where(function ($cash): void {
                            $cash->where('newer.metode_pembayaran', 'cash')
                                ->where('newer.status_pembayaran', 'paid_by_customer');
                        })->orWhere(function ($qris): void {
                            $qris->where('newer.metode_pembayaran', 'qris')
                                ->whereIn('newer.status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                        });
                    })
                    ->where(function ($later): void {
                        $later->whereColumn('newer.tgl_pembayaran', '>', 'p.tgl_pembayaran')
                            ->orWhere(function ($sameTime): void {
                                $sameTime->whereColumn('newer.tgl_pembayaran', '=', 'p.tgl_pembayaran')
                                    ->whereRaw("COALESCE(newer.created_at, '1000-01-01 00:00:00') > COALESCE(p.created_at, '1000-01-01 00:00:00')");
                            })
                            ->orWhere(function ($sameCreation): void {
                                $sameCreation->whereColumn('newer.tgl_pembayaran', '=', 'p.tgl_pembayaran')
                                    ->whereRaw("COALESCE(newer.created_at, '1000-01-01 00:00:00') = COALESCE(p.created_at, '1000-01-01 00:00:00')")
                                    ->whereColumn('newer.id_pembayaran', '>', 'p.id_pembayaran');
                            });
                    });
            });
    }
}
