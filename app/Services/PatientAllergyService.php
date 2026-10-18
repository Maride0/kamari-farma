<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Rme;
use Illuminate\Support\Facades\DB;

class PatientAllergyService
{
    public function update(Rme $rme, Dokter $doctor, ?string $allergy): void
    {
        DB::transaction(function () use ($rme, $doctor, $allergy) {
            $examination = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();
            abort_unless(
                $examination->status_rme === Rme::STATUS_CLAIMED
                && $examination->id_dokter === $doctor->id_dokter,
                403
            );

            $patient = $examination->pasien()->lockForUpdate()->firstOrFail();
            if ($patient->alergi !== $allergy) {
                $patient->update(['alergi' => $allergy]);
            }
        });
    }
}
