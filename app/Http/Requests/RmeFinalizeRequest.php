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
        return [
            'id_dokter' => ['prohibited'],
            'tanggal_kunjungan' => ['prohibited'],
            'tgl_kunjungan' => ['prohibited'],
            'registered_at' => ['prohibited'],
            'alergi' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'keluhan' => ['nullable', 'string'],
            'pemeriksaan' => ['nullable', 'string'],
            'diagnosis' => ['nullable', 'string'],
            'icd10_code_id' => ['nullable', 'integer', 'exists:icd10_codes,id'],
            'diagnosis_text' => ['nullable', 'string'],
            'assessment' => ['nullable', 'string'],
            'tindakan' => ['nullable', 'string'],
            'catatan_tambahan' => ['nullable', 'string'],
            'tekanan_darah' => ['nullable', 'string', 'max:20'],
            'nadi' => ['nullable', 'integer', 'min:0'],
            'suhu' => ['nullable', 'numeric', 'min:0'],
            'rr' => ['nullable', 'integer', 'min:0'],
            'spo2' => ['nullable', 'integer', 'min:0', 'max:100'],
            'berat_badan' => ['nullable', 'numeric', 'min:0'],
            'tinggi_badan' => ['nullable', 'numeric', 'min:0'],
            'lingkar_kepala' => ['nullable', 'numeric', 'min:0'],
            'lingkar_perut' => ['nullable', 'numeric', 'min:0'],
            'lokasi_nyeri' => ['nullable', 'string', 'max:255'],
            'skala_nyeri' => ['nullable', 'integer', 'min:1', 'max:10'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $rme = $this->route('rme');
            if (! $rme) {
                $validator->errors()->add('rme', 'RME tidak ditemukan.');
                return;
            }

            if ($rme->eResep && $rme->eResep->status_eresep !== 'final') {
                $validator->errors()->add('rme', 'Masih ada e-Resep draft. Finalisasi e-Resep dulu sebelum finalisasi RME.');
            }

            $keluhan = $this->input('keluhan', $rme->keluhan);

            if (! $keluhan) {
                $validator->errors()->add('rme', 'Keluhan wajib diisi sebelum final.');
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->nullifyEmpty([
            'tekanan_darah',
            'nadi',
            'suhu',
            'rr',
            'spo2',
            'berat_badan',
            'tinggi_badan',
            'lingkar_kepala',
            'lingkar_perut',
            'skala_nyeri',
        ]));
    }

    private function nullifyEmpty(array $fields): array
    {
        $updates = [];
        foreach ($fields as $field) {
            if ($this->has($field) && $this->input($field) === '') {
                $updates[$field] = null;
            }
        }

        return $updates;
    }
}
