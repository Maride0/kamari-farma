<?php

namespace App\Http\Requests\Kasir;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class CoaStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $amount = $this->input('opening_amount');
        if ($amount !== null) {
            $this->merge([
                'opening_amount' => preg_replace('/\\D+/', '', (string) $amount),
            ]);
        }
    }

    public function rules(): array
    {
        $rules = [
            'kode_akun' => ['required', 'string', 'max:20', Rule::unique('coas', 'kode_akun')],
            'nama_akun' => ['required', 'string', 'max:255'],
            'tipe' => ['required', 'string', 'max:20', Rule::in(['asset', 'liability', 'equity', 'revenue', 'expense'])],
            'opening_as_of_date' => ['nullable', 'date', 'required_with:opening_amount'],
            'opening_amount' => ['nullable', 'integer', 'required_with:opening_as_of_date'],
            'opening_notes' => ['nullable', 'string', 'max:255'],
        ];

        if (Schema::hasColumn('coas', 'is_active')) {
            $rules['is_active'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }
}
