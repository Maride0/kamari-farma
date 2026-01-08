<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RmeFinalizeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $rme = $this->route('rme');
            if (! $rme) {
                $validator->errors()->add('rme', 'RME tidak ditemukan.');
                return;
            }

            if (! $rme->keluhan || ! $rme->diagnosis) {
                $validator->errors()->add('rme', 'Keluhan dan diagnosis wajib diisi sebelum final.');
            }
        });
    }
}
