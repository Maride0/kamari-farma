<?php

namespace App\Http\Requests\Kasir;

use App\Models\CoaHeader;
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
            'tipe' => ['required', 'string', 'max:20', Rule::in(array_keys(CoaHeader::TYPE_OPTIONS))],
            'status' => ['required', 'string', 'max:10', Rule::in(['aktif', 'nonaktif'])],
        ];

        if (Schema::hasTable('coa_headers')) {
            $rules['header_id'] = ['required', 'integer', Rule::exists('coa_headers', 'id')
                ->whereIn('code', CoaHeader::codesForType($this->input('tipe')))];
        }

        if (Schema::hasColumn('coas', 'normal_balance_override')) {
            $rules['normal_balance_override'] = ['nullable', 'string', 'size:1', Rule::in(['D', 'K'])];
        }

        if (Schema::hasColumn('coas', 'is_active')) {
            $rules['is_active'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'header_id.required' => 'Pilih Header Akun sesuai Jenis Akun.',
            'header_id.exists' => 'Header Akun tidak tersedia atau tidak sesuai dengan Jenis Akun yang dipilih.',
        ];
    }
}
