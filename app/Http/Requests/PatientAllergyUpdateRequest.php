<?php

namespace App\Http\Requests;

use App\Models\Rme;
use Illuminate\Foundation\Http\FormRequest;

class PatientAllergyUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $doctor = $this->user()?->dokter;
        $rme = $this->route('rme');

        return $this->user()?->role === 'dokter'
            && $doctor !== null
            && $rme instanceof Rme
            && $rme->status_rme === Rme::STATUS_CLAIMED
            && $rme->id_dokter === $doctor->id_dokter;
    }

    public function rules(): array
    {
        return ['alergi' => ['present', 'nullable', 'string', 'max:2000']];
    }
}
