<?php

namespace App\Http\Controllers\Apoteker;

use App\Http\Controllers\Controller;
use App\Models\PrescriptionPickupQueue;
use App\Services\PharmacyPickupQueueService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PharmacyQueueController extends Controller
{
    public static function label(string $status): string
    {
        return match ($status) {
            PrescriptionPickupQueue::STATUS_WAITING => 'Menunggu',
            PrescriptionPickupQueue::STATUS_PREPARING => 'Disiapkan',
            PrescriptionPickupQueue::STATUS_READY => 'Siap Diambil',
            PrescriptionPickupQueue::STATUS_COMPLETED => 'Diserahkan',
            PrescriptionPickupQueue::STATUS_CANCELLED => 'Dibatalkan',
            default => $status,
        };
    }

    public function index(Request $request)
    {
        $status = $request->string('status')->toString();
        $query = PrescriptionPickupQueue::with([
            'transaksi.pasien', 'transaksi.dokter', 'transaksi.eResep',
        ])->orderBy('queue_date')->orderBy('queue_number');

        if ($status !== '' && in_array($status, PrescriptionPickupQueue::statuses(), true)) {
            $query->where('status', $status);
        } else {
            $query->whereIn('status', [
                PrescriptionPickupQueue::STATUS_WAITING,
                PrescriptionPickupQueue::STATUS_PREPARING,
                PrescriptionPickupQueue::STATUS_READY,
            ]);
            $status = 'active';
        }

        $queues = $query->limit(100)->get();

        return view('apoteker.queue.index', compact('queues', 'status'));
    }

    public function show(PrescriptionPickupQueue $queue, PharmacyPickupQueueService $service)
    {
        $queue->load([
            'transaksi.pasien', 'transaksi.dokter', 'transaksi.eResep',
            'transaksi.detailTransaksis.item', 'transaksi.detailTransaksis.eResepItem.eresep',
            'transaksi.detailTransaksis.racikanIngredient.racikan.eresep', 'transaksi.racikanPosGroups',
        ]);
        $trx = $queue->transaksi;
        $purchased = $trx ? $service->purchasedDetails($trx) : collect();
        $candidates = $trx ? $service->medicineDetails($trx) : collect();
        $valid = $trx && $queue->id_eresep === $trx->id_eresep && $service->qualifies($trx);
        $details = $purchased->whereNull('racikan_component_type');
        $racikanGroups = $purchased->where('racikan_component_type', 'ingredient')
            ->groupBy(fn ($detail) => $detail->racikanIngredient->id_racikan);
        $unavailableDetails = $candidates->whereNotIn('id_detail', $purchased->pluck('id_detail'));

        return view('apoteker.queue.show', [
            'queue' => $queue,
            'details' => $details,
            'racikanGroups' => $racikanGroups,
            'clinicalTotals' => $purchased->where('racikan_component_type', 'ingredient')->mapWithKeys(fn ($detail) => [$detail->id_detail => $service->clinicalBatchUsage($detail->racikanIngredient)]),
            'unavailableDetails' => $unavailableDetails,
            'hasInvalidDetails' => ! $valid,
            'canAdvance' => $valid && in_array($queue->status, [PrescriptionPickupQueue::STATUS_WAITING, PrescriptionPickupQueue::STATUS_PREPARING, PrescriptionPickupQueue::STATUS_READY], true),
        ]);
    }

    public function transition(Request $request, PrescriptionPickupQueue $queue, PharmacyPickupQueueService $service)
    {
        $validated = $request->validate(['status' => ['required', 'in:preparing,ready,completed']]);

        try {
            $service->transition($queue, $validated['status'], $request->user()->id);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return redirect()->route('apoteker.queue.show', $queue)->with('status', 'Status antrean diperbarui.');
    }
}
