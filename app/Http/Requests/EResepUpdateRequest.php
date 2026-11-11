<?php

namespace App\Http\Requests;

use App\Models\EResep;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class EResepUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->rulesForPrescription($this->route('eresep'));
    }

    public function rulesForPrescription(EResep|string|null $eresep): array
    {
        $prescriptionId = $eresep instanceof EResep ? $eresep->getKey() : $eresep;
        $itemExists = Rule::exists('items', 'id_item')->where('tipe_item', 'obat');

        if (Schema::hasColumn('items', 'is_active')) {
            $itemExists = $itemExists->where('is_active', true);
        }

        return [
            'draft_revision' => ['sometimes', 'string', 'size:64'],
            'tgl_eresep' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string'],
            'ordinary_items_submitted' => ['sometimes', 'boolean'],
            'items' => ['nullable', 'array'],
            'items.*.nama_item' => ['nullable', 'string'],
            'items.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('e_resep_items', 'id')->where('id_eresep', $prescriptionId)],
            'items.*.id_item' => [
                'nullable',
                'string',
                $itemExists,
                'required_with:items.*.nama_item,items.*.qty,items.*.dosis,items.*.aturan_pakai,items.*.catatan_item',
            ],
            'items.*.qty' => ['nullable', 'integer', 'min:1', 'required_with:items.*.id_item'],
            'items.*.dosis' => ['nullable', 'string', 'max:50'],
            'items.*.aturan_pakai' => ['nullable', 'string', 'max:150'],
            'items.*.catatan_item' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.id.distinct' => 'Identitas baris obat tidak boleh duplikat.',
            'items.*.id.exists' => 'Baris obat tidak ditemukan pada e-Resep ini. Muat ulang sebelum menyimpan.',
        ];
    }
}
