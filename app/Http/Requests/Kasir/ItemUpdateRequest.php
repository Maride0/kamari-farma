<?php

namespace App\Http\Requests\Kasir;

use Illuminate\Foundation\Http\FormRequest;

class ItemUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nama_item' => ['required', 'string', 'max:255'],
            'tipe_item' => ['required', 'in:obat,jasa,lainnya'],
            'satuan' => ['nullable', 'string', 'max:20'],
            'harga_default' => ['required', 'integer', 'min:0'],
            'stok' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'manual_pos_allowed' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $harga = $this->input('harga_default');

        if ($harga !== null) {
            $digits = preg_replace('/\D+/', '', (string) $harga);
            $this->merge([
                'harga_default' => $digits === '' ? 0 : (int) $digits,
            ]);
        }
    }
}
