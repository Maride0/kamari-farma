<?php

namespace App\Services;

use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Models\VisitRegistration;
use App\View\QueueNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class KasirDashboardService
{
    public function __construct(private VisitRegistrationQueueService $queue) {}

    public function data(): array
    {
        $now = CarbonImmutable::now(config('app.timezone', 'Asia/Jakarta'));
        $active = $this->activeQueue($now);
        $counts = (clone $active)->selectRaw("COALESCE(SUM(CASE WHEN attendance_status = 'arrived' AND queue_status = 'waiting' THEN 1 ELSE 0 END), 0) AS waiting")
            ->selectRaw("COALESCE(SUM(CASE WHEN queue_status = 'in_service' THEN 1 ELSE 0 END), 0) AS examining")->first();
        // One candidate per full session is enough for the committed service to resolve its real head.
        $candidateIds = (clone $active)->selectRaw("MIN(CASE WHEN attendance_status = 'arrived' AND queue_status = 'waiting' THEN id_registrasi END) AS candidate_id")
            ->groupBy('id_dokter', 'doctor_practice_schedule_id', 'service_date')->pluck('candidate_id')->filter();
        $candidates = VisitRegistration::whereIn('id_registrasi', $candidateIds)->get(['id_registrasi', 'id_dokter', 'doctor_practice_schedule_id', 'service_date', 'attendance_status', 'queue_status']);
        $callableIds = $this->queue->callableRegistrationIds($candidates);
        $attention = (clone $active)->where(function ($query) use ($callableIds, $now) {
            $query->whereIn('id_registrasi', $callableIds)
                ->orWhere(fn ($row) => $row->where('attendance_status', VisitRegistration::ATTENDANCE_ARRIVED)->where('queue_status', VisitRegistration::QUEUE_SKIPPED))
                ->orWhere(fn ($row) => $row->where('source', VisitRegistration::SOURCE_RESERVATION)
                    ->where('attendance_status', VisitRegistration::ATTENDANCE_NOT_ARRIVED)
                    ->where('session_start_at', '<=', $now)->where('session_end_at', '>', $now));
        });
        $attentionCount = (clone $attention)->count();
        $attentionIds = (clone $attention)
            ->orderByRaw("CASE WHEN attendance_status = 'arrived' AND queue_status = 'waiting' THEN 0 WHEN attendance_status = 'arrived' AND queue_status = 'skipped' THEN 1 ELSE 2 END")
            ->orderBy('created_at')->orderBy('session_start_at')
            ->orderBy('queue_number')->orderBy('id_registrasi')->limit(5)->pluck('id_registrasi');
        $pool = VisitRegistration::with(['pasien', 'dokter.user'])->whereIn('id_registrasi', $attentionIds)->get()->keyBy('id_registrasi');
        app(DoctorScheduleService::class)->primeRegistrationSessions($pool);
        $actions = [];
        foreach ($pool as $row) {
            if (! $row->isInOpenSession($now)) {
                continue;
            }
            if (in_array($row->id_registrasi, $callableIds, true)) {
                $actions[$row->id_registrasi] = ['label' => 'Panggil', 'route' => 'kasir.pendaftaran.registration.call'];
            } elseif ($row->attendance_status === VisitRegistration::ATTENDANCE_ARRIVED && $row->queue_status === VisitRegistration::QUEUE_SKIPPED) {
                $actions[$row->id_registrasi] = ['label' => 'Masukkan Kembali', 'route' => 'kasir.pendaftaran.registration.requeue'];
            } elseif ($row->source === VisitRegistration::SOURCE_RESERVATION && $row->attendance_status === VisitRegistration::ATTENDANCE_NOT_ARRIVED
                && $row->session_start_at <= $now && $row->session_end_at > $now) {
                $actions[$row->id_registrasi] = ['label' => 'Tandai Hadir', 'route' => 'kasir.pendaftaran.registration.check-in'];
            }
        }

        $ready = Rme::where('status_rme', Rme::STATUS_FINAL)
            ->where(fn ($query) => $query->whereDoesntHave('eResep')->orWhereHas('eResep', fn ($rx) => $rx->where('status_eresep', 'final')))
            ->tap(fn ($q) => app(ClinicalSaleClaimService::class)->availableVisits($q));
        $readyCount = (clone $ready)->count();
        $readyVisits = (clone $ready)->with(['pasien', 'dokter.user', 'eResep'])->orderByDesc('tgl_kunjungan')->orderByDesc('id_rme')->limit(5)->get();
        $pending = $this->unpaidTransactions();
        $pendingCount = (clone $pending)->count();
        $pendingTransactions = (clone $pending)->select('transaksi_penjualans.*')
            ->selectSub(Pembayaran::whereColumn('pembayarans.id_transaksi', 'transaksi_penjualans.id_transaksi')->latestAttempt()->select('id_pembayaran')->limit(1), 'latest_payment_id')
            ->with('pasien')->orderByDesc('created_at')->orderByDesc('id_transaksi')->limit(5)->get();
        $attempts = Pembayaran::whereIn('id_pembayaran', $pendingTransactions->pluck('latest_payment_id')->filter())->get()->keyBy('id_pembayaran');
        foreach ($pendingTransactions as $transaction) {
            $transaction->setRelation('dashboard_payment', $attempts->get($transaction->latest_payment_id));
        }

        $successful = $this->authoritativeSuccessfulPayments($now->startOfDay(), $now->endOfDay());
        $breakdown = collect(['cash' => 'Tunai', 'qris' => 'QRIS'])->mapWithKeys(function ($label, $method) use ($successful) {
            $payments = (clone $successful)->where('metode_pembayaran', $method);

            return [$method => ['label' => $label, 'count' => (int) (clone $payments)->distinct()->count('id_transaksi'), 'gross' => (int) (clone $payments)->sum('gross_amount')]];
        });

        return [
            'registrationsToday' => VisitRegistration::whereIn('queue_status', VisitRegistration::ACTIVE_QUEUE_STATUSES)
                ->activeAt($now, false, true)
                ->whereDate('service_date', '<=', $now->toDateString())
                ->count(),
            'waitingCount' => (int) $counts->waiting, 'examiningCount' => (int) $counts->examining,
            'queueCodes' => QueueNumber::forRegistrations($pool), 'queueActions' => $actions,
            'attentionRows' => $attentionIds->map(fn ($id) => $pool[$id]), 'attentionCount' => $attentionCount,
            'readyVisits' => $readyVisits, 'readyCount' => $readyCount,
            'pendingTransactions' => $pendingTransactions, 'pendingCount' => $pendingCount,
            'successfulGross' => (int) (clone $successful)->sum('gross_amount'),
            'successfulTransactions' => (int) (clone $successful)->distinct()->count('id_transaksi'),
            'breakdown' => $breakdown,
        ];
    }

    private function activeQueue(CarbonImmutable $now): Builder
    {
        return VisitRegistration::whereIn('queue_status', VisitRegistration::ACTIVE_QUEUE_STATUSES)
            ->activeAt($now, true, true)
            ->whereDate('service_date', '<=', $now->toDateString());
    }

    public static function queueStatus(VisitRegistration $row): string
    {
        if ($row->isExpiredReservation()) {
            return 'Belum Hadir • Sesi Habis';
        }
        if (in_array($row->queue_status, VisitRegistration::ACTIVE_QUEUE_STATUSES, true)
            && app(DoctorScheduleService::class)->registrationSessionError($row) === DoctorScheduleService::CONFLICT_MESSAGE) {
            return 'Konflik sesi tersimpan • Hubungi admin';
        }
        $attendance = $row->attendance_status === VisitRegistration::ATTENDANCE_ARRIVED ? 'Hadir' : 'Belum Hadir';
        $queue = match ($row->queue_status) {
            'waiting' => 'Menunggu', 'called' => 'Dipanggil', 'skipped' => 'Dilewati', 'in_service' => 'Sedang Diperiksa', default => 'Tidak Aktif',
        };

        return $attendance.' • '.$queue;
    }

    public static function paymentStatus(?Pembayaran $payment): string
    {
        if (! $payment) {
            return 'Belum ada pembayaran';
        }
        if ($payment->metode_pembayaran === 'qris') {
            return match (Pembayaran::normalizeQrisStatus($payment->status_pembayaran)) {
                'unpaid', 'pending', 'created', 'authorize' => 'QRIS aktif · cek status di POS',
                'expired' => 'QRIS kedaluwarsa · lanjutkan di POS', 'failed' => 'QRIS gagal · lanjutkan di POS',
                default => 'Periksa pembayaran di POS',
            };
        }

        return 'Tunai belum lunas';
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

    private function unpaidTransactions(): Builder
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

        return TransaksiPenjualan::where('status_pembayaran', 'unpaid')->whereDoesntHave('pembayarans', $successful);
    }
}
