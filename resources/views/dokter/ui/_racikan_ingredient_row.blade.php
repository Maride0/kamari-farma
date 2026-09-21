@php
    $ingredientName = $ingredient?->nama_item_snapshot ?? $ingredient?->item?->nama_item ?? '';
    $ingredientId = $ingredient?->id_item ?? '';
    $ingredientUnit = $ingredient?->satuan_snapshot ?? '';
@endphp
<div class="grid items-end gap-3 rounded-lg border border-slate-200 bg-white p-3 sm:grid-cols-12" data-ingredient-row>
    <div class="relative sm:col-span-4">
        <label class="block text-xs font-semibold text-slate-700">Obat</label>
        <input type="text" value="{{ $ingredientName }}" placeholder="Cari obat" data-racikan-item-input class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" autocomplete="off" />
        <input type="hidden" name="ingredients[{{ $index }}][id_item]" value="{{ $ingredientId }}" data-racikan-item-id />
        <div class="racikan-item-results absolute z-20 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"></div>
    </div>
    <div class="sm:col-span-2"><label class="block text-xs font-semibold text-slate-700">Jumlah</label><input type="number" step="0.001" min="0.001" name="ingredients[{{ $index }}][qty]" value="{{ $ingredient?->qty ?? '' }}" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /></div>
    <div class="sm:col-span-2"><label class="block text-xs font-semibold text-slate-700">Satuan Klinis</label><input type="text" maxlength="20" name="ingredients[{{ $index }}][satuan_snapshot]" value="{{ $ingredientUnit }}" placeholder="mg, tablet, mL" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /></div>
    <div class="sm:col-span-3"><label class="block text-xs font-semibold text-slate-700">Dosis/Catatan Bahan</label><input type="text" maxlength="50" name="ingredients[{{ $index }}][dosis]" value="{{ $ingredient?->dosis ?? '' }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /></div>
    <button type="button" data-remove-ingredient class="sm:col-span-1 rounded-lg border border-red-200 bg-red-50 px-2 py-2 text-xs font-semibold text-red-700 hover:bg-red-100">Hapus</button>
</div>
