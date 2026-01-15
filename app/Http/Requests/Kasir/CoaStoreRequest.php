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

    public function rules(): array
    {
        $rules = [
            'kode_akun' => ['required', 'string', 'max:20', Rule::unique('coas', 'kode_akun')],
            'nama_akun' => ['required', 'string', 'max:255'],
            'tipe' => ['required', 'string', 'max:20', Rule::in(['asset', 'liability', 'equity', 'revenue', 'expense'])],
        ];

        if (Schema::hasColumn('coas', 'is_active')) {
            $rules['is_active'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }
}
