<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Http\Requests\PatientAllergyUpdateRequest;
use App\Models\Rme;
use App\Services\PatientAllergyService;
use Illuminate\Http\RedirectResponse;

class PatientAllergyController extends Controller
{
    public function __invoke(PatientAllergyUpdateRequest $request, Rme $rme, PatientAllergyService $service): RedirectResponse
    {
        $service->update($rme, $request->user()->dokter, $request->validated('alergi'));

        return redirect()->route('dokter.ui.rme.show', $rme)
            ->with('success', 'Informasi alergi pasien diperbarui.');
    }
}
