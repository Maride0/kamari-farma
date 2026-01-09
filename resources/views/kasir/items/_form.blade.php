@php
    $item = $item ?? null;
    $isActive = old('is_active', $item?->is_active ?? true);
    $hargaValue = old('harga_default', $item?->harga_default ?? '');
@endphp

<div class="grid gap-6 lg:grid-cols-2">
    <div>
        <label class="text-sm font-semibold text-gray-700">Nama Item</label>
        <input
            type="text"
            name="nama_item"
            value="{{ old('nama_item', $item?->nama_item) }}"
            class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
        />
        @error('nama_item')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-gray-700">Tipe Item</label>
        <select
            name="tipe_item"
            class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
        >
            @foreach (['obat' => 'Obat', 'jasa' => 'Jasa', 'lainnya' => 'Lainnya'] as $value => $label)
                <option value="{{ $value }}" @selected(old('tipe_item', $item?->tipe_item ?? 'obat') === $value)>
                    {{ $label }}
                </option>
            @endforeach
        </select>
        @error('tipe_item')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-gray-700">Satuan</label>
        <input
            type="text"
            name="satuan"
            value="{{ old('satuan', $item?->satuan) }}"
            class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
        />
        @error('satuan')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-gray-700">Harga Default</label>
        <div class="relative mt-2">
            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm font-semibold text-gray-500">Rp</span>
            <input
                type="text"
                name="harga_default"
                inputmode="numeric"
                value="{{ $hargaValue }}"
                data-rupiah-input
                class="w-full rounded-lg border border-gray-200 bg-white py-2 pl-10 pr-3 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
            />
        </div>
        @error('harga_default')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div class="lg:col-span-2">
        <label class="inline-flex items-center gap-2 text-sm font-semibold text-gray-700">
            <input
                type="checkbox"
                name="is_active"
                value="1"
                class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                @checked($isActive)
            />
            Aktif
        </label>
        @error('is_active')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>
</div>

<script>
    (function () {
        const input = document.querySelector('[data-rupiah-input]');
        if (!input) return;

        const formatDigits = (value) => {
            const digits = String(value || '').replace(/\D+/g, '');
            if (!digits) return '';
            return digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        };

        const applyFormat = () => {
            const prev = input.value;
            const caret = input.selectionStart ?? prev.length;
            const digitsBefore = prev.slice(0, caret).replace(/\D+/g, '').length;
            const formatted = formatDigits(prev);
            input.value = formatted;
            let pos = 0;
            let digitsSeen = 0;
            while (pos < formatted.length && digitsSeen < digitsBefore) {
                if (/\d/.test(formatted[pos])) {
                    digitsSeen += 1;
                }
                pos += 1;
            }
            input.setSelectionRange(pos, pos);
        };

        input.addEventListener('input', applyFormat);
        input.addEventListener('blur', applyFormat);
        applyFormat();
    })();
</script>
