<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;

class KasirDashboardController extends Controller
{
    public function index(): View
    {
        $today = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'));
        $start = $today->startOfDay();
        $end = $today->endOfDay();

        $successfulPayments = $this->authoritativeSuccessfulPayments($start, $end);
        $successfulGross = (int) (clone $successfulPayments)->sum('gross_amount');
        $successfulTransactions = (int) (clone $successfulPayments)->distinct()->count('id_transaksi');

        $breakdown = collect(['cash' => 'Tunai', 'qris' => 'QRIS'])
            ->mapWithKeys(function (string $label, string $method) use ($successfulPayments) {
                $methodPayments = (clone $successfulPayments)->where('metode_pembayaran', $method);

                return [$method => [
                    'label' => $label,
                    'count' => (int) (clone $methodPayments)->distinct()->count('id_transaksi'),
                    'gross' => (int) (clone $methodPayments)->sum('gross_amount'),
                ]];
            });

        $pendingQuery = $this->actionableUnpaidTransactions();
        $pendingCount = (clone $pendingQuery)->count('transaksi_penjualans.id_transaksi');
        $pendingTransactions = (clone $pendingQuery)
            ->with([
                'pasien',
                'pembayarans' => fn ($query) => $query->latest('created_at'),
            ])
            ->orderByDesc('transaksi_penjualans.created_at')
            ->limit(5)
            ->get();

        $pendingTransactions->each(function (TransaksiPenjualan $transaction): void {
            $transaction->dashboard_payment = $transaction->pembayarans->first();
        });

        return view('dashboards.kasir', [
            'successfulGross' => $successfulGross,
            'successfulTransactions' => $successfulTransactions,
            'registrationsToday' => Rme::query()
                ->whereNotNull('registered_at')
                ->whereBetween('registered_at', [$start, $end])
                ->count(),
            'pendingCount' => (int) $pendingCount,
            'breakdown' => $breakdown,
            'pendingTransactions' => $pendingTransactions,
        ]);
    }

    /**
     * Returns one latest successful customer payment per transaction.
     * The date filter is applied after latest-successful selection so an older
     * payment is never counted when a later success exists outside today.
     */
    private function authoritativeSuccessfulPayments(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        $query = Pembayaran::query()
            ->whereNotNull('tgl_pembayaran')
            ->whereBetween('tgl_pembayaran', [$start, $end])
            ->where(function ($status) {
                $status->where(function ($cash) {
                    $cash->where('metode_pembayaran', 'cash')
                        ->where('status_pembayaran', 'paid_by_customer');
                })->orWhere(function ($qris) {
                    $qris->where('metode_pembayaran', 'qris')
                        ->whereIn('status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                });
            });

        return $query->whereNotExists(function ($newer) {
            $newer->selectRaw('1')
                ->from('pembayarans as newer_payments')
                ->whereColumn('newer_payments.id_transaksi', 'pembayarans.id_transaksi')
                ->whereNotNull('newer_payments.tgl_pembayaran')
                ->where(function ($status) {
                    $status->where(function ($cash) {
                        $cash->where('newer_payments.metode_pembayaran', 'cash')
                            ->where('newer_payments.status_pembayaran', 'paid_by_customer');
                    })->orWhere(function ($qris) {
                        $qris->where('newer_payments.metode_pembayaran', 'qris')
                            ->whereIn('newer_payments.status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                    });
                })
                ->where(function ($later) {
                    $later->whereColumn('newer_payments.tgl_pembayaran', '>', 'pembayarans.tgl_pembayaran')
                        ->orWhere(function ($sameTime) {
                            $sameTime->whereColumn('newer_payments.tgl_pembayaran', '=', 'pembayarans.tgl_pembayaran')
                                ->whereColumn('newer_payments.created_at', '>', 'pembayarans.created_at');
                        })
                        ->orWhere(function ($sameCreation) {
                            $sameCreation->whereColumn('newer_payments.tgl_pembayaran', '=', 'pembayarans.tgl_pembayaran')
                                ->whereColumn('newer_payments.created_at', '=', 'pembayarans.created_at')
                                ->whereColumn('newer_payments.id_pembayaran', '>', 'pembayarans.id_pembayaran');
                        });
                });
        });
    }

    private function actionableUnpaidTransactions(): Builder
    {
        $successful = function ($query): void {
            $query->whereNotNull('tgl_pembayaran')
                ->where(function ($status) {
                    $status->where(function ($cash) {
                        $cash->where('metode_pembayaran', 'cash')
                            ->where('status_pembayaran', 'paid_by_customer');
                    })->orWhere(function ($qris) {
                        $qris->where('metode_pembayaran', 'qris')
                            ->whereIn('status_pembayaran', ['paid_by_customer', 'settled_to_bank']);
                    });
                });
        };

        return TransaksiPenjualan::query()
            ->where('transaksi_penjualans.status_pembayaran', 'unpaid')
            ->whereDoesntHave('pembayarans', $successful)
            ->where(function ($actionable) {
                $actionable->whereDoesntHave('pembayarans')
                    ->orWhereHas('pembayarans', function ($payment) {
                        $payment->whereIn('status_pembayaran', ['unpaid', 'pending'])
                            ->whereRaw('pembayarans.created_at = (select max(p2.created_at) from pembayarans as p2 where p2.id_transaksi = pembayarans.id_transaksi)');
                    });
            });
    }
}
