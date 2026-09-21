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

    public function show(PrescriptionPickupQueue $queue)
    {
        $queue->load([
            'transaksi.pasien', 'transaksi.dokter', 'transaksi.eResep',
            'transaksi.detailTransaksis.item', 'transaksi.detailTransaksis.eResepItem.eresep',
        ]);
        $details = $this->purchasedDetails($queue);

        return view('apoteker.queue.show', [
            'queue' => $queue,
            'details' => $details,
            'hasInvalidDetails' => $details->isEmpty(),
            'canAdvance' => $details->isNotEmpty() && in_array($queue->status, [PrescriptionPickupQueue::STATUS_WAITING, PrescriptionPickupQueue::STATUS_PREPARING, PrescriptionPickupQueue::STATUS_READY], true),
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

    private function purchasedDetails(PrescriptionPickupQueue $queue)
    {
        $trx = $queue->transaksi;
        $details = $trx?->detailTransaksis ?? collect();

        return $details->filter(function ($detail) use ($queue) {
            $item = $detail->item;
            $eItem = $detail->eResepItem;
            $eresep = $eItem?->eresep;

            return $detail->source === 'eresep'
                && $detail->eresep_item_id !== null
                && $item?->tipe_item === 'obat'
                && $eresep?->id_eresep === $queue->transaksi->id_eresep
                && $queue->id_eresep === $queue->transaksi->id_eresep
                && $eresep->id_pasien === $queue->transaksi->id_pasien
                && ($queue->transaksi->id_rme === null || $eresep->id_rme === $queue->transaksi->id_rme)
                && $eresep->status_eresep === 'final';
        });
    }
}
