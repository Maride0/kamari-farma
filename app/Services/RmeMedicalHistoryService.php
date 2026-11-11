<?php

namespace App\Services;

use App\Models\Rme;
use Illuminate\Database\Eloquent\Collection;

class RmeMedicalHistoryService
{
    public function previousFinalRecords(Rme $current): Collection
    {
        // Wall-time chronology matches the displayed visit date. Date-only legacy
        // visits use the start of that day; equal times are ordered by record ID.
        // Separate date/time expressions work with both MySQL and SQLite.
        $dateExpression = 'SUBSTR(COALESCE(registered_at, tgl_kunjungan), 1, 10)';
        $timeExpression = "COALESCE(SUBSTR(registered_at, 12, 8), '00:00:00')";
        $date = ($current->registered_at ?? $current->tgl_kunjungan)->format('Y-m-d');
        $time = $current->registered_at?->format('H:i:s') ?? '00:00:00';

        return Rme::query()
            ->with([
                'dokter.user', 'icd10Code',
                'eResep' => fn ($query) => $query->where('status_eresep', 'final')
                    ->where(fn ($identity) => $identity->where('id_pasien', $current->id_pasien)->orWhereNull('id_pasien'))
                    ->with([
                        'items' => fn ($items) => $items->orderBy('id'),
                        'racikans.ingredients',
                    ]),
            ])
            ->where('id_pasien', $current->id_pasien)
            ->where('status_rme', Rme::STATUS_FINAL)
            ->where('id_rme', '!=', $current->id_rme)
            ->where(function ($query) use ($dateExpression, $timeExpression, $date, $time, $current) {
                $query->whereRaw("$dateExpression < ?", [$date])
                    ->orWhere(function ($query) use ($dateExpression, $timeExpression, $date, $time, $current) {
                        $query->whereRaw("$dateExpression = ?", [$date])
                            ->where(function ($query) use ($timeExpression, $time, $current) {
                                $query->whereRaw("$timeExpression < ?", [$time])
                                    ->orWhere(function ($query) use ($timeExpression, $time, $current) {
                                        $query->whereRaw("$timeExpression = ?", [$time])
                                            ->where('id_rme', '<', $current->id_rme);
                                    });
                            });
                    });
            })
            ->orderByRaw("$dateExpression DESC")
            ->orderByRaw("$timeExpression DESC")
            ->orderByDesc('id_rme')
            ->get();
    }
}
