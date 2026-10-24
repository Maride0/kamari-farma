@php
    $medicine = old('tipe_item', $item?->tipe_item ?? 'obat') === 'obat';
    $strengthBase = $item?->exists ? app(\App\Services\MedicineStrengthService::class)->baseCode($item) : null;
@endphp
<fieldset class="col-span-full rounded-xl border border-slate-200 bg-slate-50/70 p-4" data-strength-section @if (! $medicine) hidden disabled @endif>
    <legend class="px-1 text-sm font-semibold text-slate-800">Kekuatan Obat</legend>
    <input type="hidden" name="strength_form" value="1">
    <p class="mb-3 text-xs text-slate-500">Isi kandungan obat per satuan bentuk, misalnya 500 mg per tablet.</p>
    <div class="grid max-w-3xl gap-3 sm:grid-cols-3">
        <label class="text-sm font-medium text-slate-700">Nilai Kekuatan
            <input name="strength_value" type="number" step="0.000001" min="0.000001" inputmode="decimal" value="{{ \App\View\RacikanPresentation::input(old('strength_value', $item?->strength_value)) }}" placeholder="500" class="mt-1.5 w-full rounded-lg border-slate-300 text-sm">
            <span class="mt-1 block text-xs font-normal text-slate-500">Angka kandungan pada setiap satuan bentuk.</span>
        </label>
        <label class="text-sm font-medium text-slate-700">Satuan Kekuatan
            <select name="strength_unit" class="mt-1.5 w-full rounded-lg border-slate-300 text-sm">
                <option value="">—</option>
                <option value="MG" @selected(strtoupper(old('strength_unit', $item?->strength_unit) ?? '') === 'MG')>mg</option>
            </select>
            <span class="mt-1 block text-xs font-normal text-slate-500">Satuan nilai kandungan obat.</span>
        </label>
        <label class="text-sm font-medium text-slate-700">Satuan Bentuk (per)
            <input type="text" value="{{ $strengthBase }}" data-strength-denominator readonly class="mt-1.5 w-full rounded-lg border-slate-300 bg-slate-100 text-sm">
            <span class="mt-1 block text-xs font-normal text-slate-500">Mengikuti satuan dasar produk.</span>
        </label>
    </div>
    <input type="hidden" name="dose_calculation_enabled" value="0">
    <label class="mt-3 flex items-start gap-2 text-sm font-medium text-slate-700">
        <input type="checkbox" name="dose_calculation_enabled" value="1" data-strength-enabled @checked(old('dose_calculation_enabled', $item?->dose_calculation_enabled ?? false)) class="rounded border-slate-300 text-blue-700">
        <span>Dapat Digunakan sebagai Bahan Racikan Terstruktur<span class="mt-0.5 block text-xs font-normal text-slate-500">Jika aktif, perhitungan dosis terstruktur memakai nilai dan satuan di atas.</span></span>
    </label>
    <p data-strength-guidance class="mt-1 text-xs text-amber-700"></p>
    @foreach (['strength_value', 'strength_unit', 'strength_denominator_unit', 'dose_calculation_enabled'] as $field)
        @error($field)<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
    @endforeach
</fieldset>
<script src="{{ asset('js/medicine-strength-form.js') }}" defer></script>
