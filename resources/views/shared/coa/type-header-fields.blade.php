@php
    $selectedType = old('tipe', $coa?->tipe ?? 'aset');
    $selectedHeader = old('header_id', $coa?->header_id);
@endphp
<div>
    <label for="coa-type" class="text-sm font-semibold text-slate-700">Tipe Akun</label>
    <select id="coa-type" name="tipe" required data-coa-type class="mt-2 w-full rounded-lg border-slate-200 text-sm">
        @foreach ($tipeOptions as $value => $label)
            <option value="{{ $value }}" @selected($selectedType === $value)>{{ $label }}</option>
        @endforeach
    </select>
    @error('tipe') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
</div>
<div>
    <label for="coa-header" class="text-sm font-semibold text-slate-700">Header Akun</label>
    <select id="coa-header" name="header_id" required data-coa-header class="mt-2 w-full rounded-lg border-slate-200 text-sm">
        <option value="">Pilih header sesuai tipe akun</option>
        @foreach ($headers as $header)
            @php($compatible = $header->accountType() === $selectedType)
            <option value="{{ $header->id }}" data-type="{{ $header->accountType() }}" @selected($compatible && (string) $selectedHeader === (string) $header->id) @if (! $compatible) hidden disabled @endif>{{ $header->code }} — {{ $header->name }}</option>
        @endforeach
    </select>
    <p class="mt-1 text-xs text-slate-500">Header mengikuti tipe akun yang dipilih.</p>
    @if ($coa && ! $coa->header_id && $coa->header_akun)
        <p class="mt-1 text-xs text-amber-700">Header lama: {{ $coa->header_akun }}. Pilih header yang sesuai sebelum menyimpan.</p>
    @endif
    @error('header_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
</div>
