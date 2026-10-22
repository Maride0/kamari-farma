@php
    $ingredientName = $ingredient?->nama_item_snapshot ?? $ingredient?->item?->nama_item ?? '';
    $ingredientId = $ingredient?->id_item ?? '';
    $ingredientUnit = $ingredient?->satuan_snapshot ?? '';
    $expectedUnit = app(\App\Services\RacikanClinicalUnitService::class)->code($ingredient?->item);
    $needsUnitReview = $ingredient && ($expectedUnit === null || mb_strtolower(trim($ingredientUnit)) !== mb_strtolower($expectedUnit));
    $structured = !$ingredient || $ingredient->isStructuredDose();
    $outputUnit = $outputUnit ?? 'bungkus';
@endphp
<div class="grid items-end gap-3 rounded-lg border border-slate-200 bg-white p-3 sm:grid-cols-12" data-ingredient-row>
    @if ($ingredient)
        <input type="hidden" name="ingredients[{{ $index }}][ingredient_id]" value="{{ $ingredient->id }}" data-ingredient-id>
    @endif
    <div class="relative sm:col-span-4">
        <label class="block text-xs font-semibold text-slate-700">Obat</label>
        <input type="text" value="{{ $ingredientName }}" placeholder="Cari obat" data-racikan-item-input @readonly($ingredient !== null) class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" autocomplete="off" />
        <input type="hidden" name="ingredients[{{ $index }}][id_item]" value="{{ $ingredientId }}" data-racikan-item-id />
        @if ($ingredient)<p class="mt-1 text-xs text-slate-500">Untuk mengganti obat, tambahkan bahan baru lalu hapus baris ini.</p>@endif
        <div class="racikan-item-results absolute z-20 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"></div>
    </div>
    @if ($structured)
        <div class="sm:col-span-2"><label data-quantity-label class="block text-xs font-semibold text-slate-700">Dosis per {{ ucfirst($outputUnit) }}</label><div class="flex items-center gap-2"><input type="number" step="0.000001" min="0.000001" max="999999.999999" name="ingredients[{{ $index }}][dose_value]" value="{{ $ingredient?->dose_value !== null ? (string) \Brick\Math\BigDecimal::of($ingredient->dose_value)->stripTrailingZeros() : '' }}" data-dose-input required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /><span>mg</span></div><input type="hidden" name="ingredients[{{ $index }}][dose_unit]" value="MG"></div>
        <div class="sm:col-span-2"><span class="block text-xs font-semibold text-slate-700">Kekuatan Obat</span><p data-strength-preview data-strength="{{ $ingredient?->strength_value_snapshot ?? '' }}" data-denominator="{{ $ingredient?->strength_denominator_snapshot ?? '' }}" class="mt-1 break-words text-sm text-slate-700">{{ $ingredient ? \App\View\RacikanPresentation::number($ingredient->strength_value_snapshot).' mg/'.$ingredient->strength_denominator_snapshot : 'Pilih obat' }}</p><p class="mt-1 text-xs text-slate-500">Setara <span data-equivalent-preview>{{ $ingredient ? \App\View\RacikanPresentation::number($ingredient->qty).' '.$ingredient->satuan_snapshot.' per '.$outputUnit : '—' }}</span></p></div>
    @else
    <div class="sm:col-span-2"><label data-quantity-label class="block text-xs font-semibold text-slate-700">Jumlah per {{ ucfirst($outputUnit) }}</label><input type="number" step="0.001" min="0.001" name="ingredients[{{ $index }}][qty]" value="{{ $ingredient?->qty !== null ? (string) \Brick\Math\BigDecimal::of($ingredient->qty)->stripTrailingZeros() : '' }}" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /></div>
    <div class="sm:col-span-2"><label class="block text-xs font-semibold text-slate-700">Satuan</label><input type="text" maxlength="20" name="ingredients[{{ $index }}][satuan_snapshot]" value="{{ $ingredientUnit }}" placeholder="Pilih obat" readonly data-racikan-unit required class="mt-1 w-full rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-sm uppercase" /><p data-unit-guidance class="mt-1 text-xs text-amber-700">{{ $needsUnitReview ? 'Satuan tersimpan dipertahankan. Untuk mengganti obat, tambahkan bahan baru lalu hapus baris ini.' : '' }}</p></div>
    @endif
    <div class="sm:col-span-3"><label class="block text-xs font-semibold text-slate-700">Catatan Bahan</label><input type="text" maxlength="50" placeholder="Opsional" name="ingredients[{{ $index }}][dosis]" value="{{ $ingredient?->dosis ?? '' }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /><input type="hidden" name="ingredients[{{ $index }}][catatan_item]" value="{{ $ingredient?->catatan_item ?? '' }}" />@if ($ingredient?->catatan_item)<p class="mt-1 text-xs text-slate-500">{{ $ingredient->catatan_item }}</p>@endif</div>
    <button type="button" data-remove-ingredient class="sm:col-span-1 rounded-lg border border-red-200 bg-red-50 px-2 py-2 text-xs font-semibold text-red-700 hover:bg-red-100">Hapus</button>
</div>
