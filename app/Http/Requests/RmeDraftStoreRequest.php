<?php

namespace App\Http\Requests;

use App\Models\Pasien;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RmeDraftStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'pasien_id' => ['required', 'string'],
            'tanggal_kunjungan' => ['nullable', 'date'],
            'pasien' => ['nullable', 'array'],
            'pasien.nama_pasien' => ['nullable', 'string'],
            'pasien.no_rm' => ['nullable', 'string'],
            'pasien.tgl_lahir' => ['nullable', 'date'],
            'pasien.jenis_kelamin' => ['nullable', 'in:L,P'],
            'pasien.alamat' => ['nullable', 'string'],
            'pasien.no_telp' => ['nullable', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $pasienId = $this->input('pasien_id');
            if (! $pasienId) {
                return;
            }

            if (Pasien::whereKey($pasienId)->exists()) {
                return;
            }

            $pasienPayload = $this->input('pasien');
            if (! is_array($pasienPayload)) {
                $validator->errors()->add('pasien_id', 'Pasien tidak ditemukan.');
                return;
            }

            foreach (['no_rm', 'tgl_lahir', 'jenis_kelamin'] as $field) {
                if (empty($pasienPayload[$field])) {
                    $validator->errors()->add("pasien.$field", 'Field ini wajib diisi.');
                }
            }
        });
    }
}
