@php
    $item = $item ?? null;
    $isActive = old('is_active', $item?->is_active ?? true);
    $hargaValue = old('harga_default', $item?->harga_default ?? '');
    $satuans = $satuans ?? collect();
    $isJasa = old('tipe_item', $item?->tipe_item) === 'jasa';
    $manualPosProtected = in_array($item?->id_item, ['JSA001', \App\Services\Kasir\RacikanPosComponentService::FEE_ITEM_ID], true);
    $defaultUnit = $item?->sellingUnit();
    $serviceUnitCode = $item?->sellingUnitCode()
        ?? 'jasa';
    $utamaSelected = old('satuan_utama', $defaultUnit?->satuan?->kode ?? $item?->satuan ?? 'unit');
    $baseUnit = $item?->baseUnit();
    $stockUnitCode = $baseUnit?->satuan?->kode ?? ($item?->satuan ?? null);
    $mainUnitOptions = $satuans;
    if ($item?->exists) {
        $configuredUnitIds = $item->itemUnits->pluck('satuan_id');
        $mainUnitOptions = $configuredUnitIds->isNotEmpty()
            ? $satuans->whereIn('id', $configuredUnitIds)
            : $satuans->where('kode', $item->satuan);
    }
@endphp

<div class="grid gap-6 lg:grid-cols-2" data-numeric-wheel-guard>
    <div>
        <label class="text-sm font-semibold text-slate-700">Nama Item</label>
        <input
            type="text"
            name="nama_item"
            value="{{ old('nama_item', $item?->nama_item) }}"
            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
        />
        @error('nama_item')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-slate-700">Tipe Item</label>
        <select
            name="tipe_item"
            data-item-type
            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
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

    <div class="lg:col-span-2 {{ $isJasa ? '' : 'hidden' }}" data-manual-pos-field>
        @if ($manualPosProtected)
            <p class="text-sm text-slate-600">Penjualan langsung tanpa RME tidak tersedia untuk konsultasi atau Jasa Racik.</p>
        @else
            <label class="inline-flex items-center gap-2 text-sm font-semibold text-slate-700">
                <input type="checkbox" name="manual_pos_allowed" value="1" class="h-4 w-4 rounded border-slate-300 text-indigo-600" @checked(old('manual_pos_allowed', $item?->manual_pos_allowed ?? false))>
                Boleh dijual langsung di POS tanpa RME
            </label>
            @error('manual_pos_allowed') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        @endif
    </div>

    <div>
        <label class="text-sm font-semibold text-slate-700">Harga Satuan</label>
        <div class="relative mt-2">
            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm font-semibold text-slate-500">Rp</span>
            <input
                type="text"
                name="harga_default"
                inputmode="numeric"
                value="{{ $hargaValue }}"
                data-rupiah-input
                class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-10 pr-3 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
            />
        </div>
        @error('harga_default')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div class="lg:col-span-2 rounded-lg border border-slate-200 bg-slate-50 p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm font-semibold text-slate-800">Satuan Produk</p>
        </div>

        @if ($isJasa)
            <div class="mt-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-600">
                <span class="font-semibold text-slate-700">Satuan layanan: {{ strtoupper($serviceUnitCode) }}</span>
                <span class="mt-1 block">Satuan ini menjadi sumber tagihan POS baru; item jasa tidak memakai konversi kemasan atau stok.</span>
            </div>
            <input type="hidden" name="satuan_utama" value="{{ $serviceUnitCode }}" />
        @else
            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                <div>
                    <label class="text-sm font-semibold text-slate-700">Satuan Utama <span class="text-red-500">*</span></label>
                    <select
                        name="satuan_utama"
                        class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        data-satuan-utama
                    >
                        @foreach ($mainUnitOptions as $satuan)
                            <option value="{{ $satuan->kode }}" @selected($utamaSelected === $satuan->kode)>
                                {{ strtoupper($satuan->kode) }} - {{ $satuan->nama }}
                            </option>
                        @endforeach
                    </select>
                    @error('satuan_utama')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700">
                Satuan utama adalah satuan jual. Stok dicatat dalam satuan dasar.
            </div>

        @endif
    </div>

    @include('admin.items._strength')

    @if ($isJasa)
        <p class="text-sm text-slate-600">Item jasa tidak menggunakan stok.</p>
    @else
    <div>
        <label class="text-sm font-semibold text-slate-700">Stok{{ $stockUnitCode ? ' ('.strtoupper($stockUnitCode).')' : ' (satuan dasar)' }}</label>
        <input
            type="number"
            name="stok"
            min="0"
            value="{{ old('stok', $item?->stok ?? 0) }}"
            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
        />
        @error('stok')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    @endif

    <div class="lg:col-span-2">
        <label class="inline-flex items-center gap-2 text-sm font-semibold text-slate-700">
            <input
                type="checkbox"
                name="is_active"
                value="1"
                class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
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
        const type = document.querySelector('[data-item-type]');
        const field = document.querySelector('[data-manual-pos-field]');
        if (type && field) {
            type.addEventListener('change', () => field.classList.toggle('hidden', type.value !== 'jasa'));
        }
    })();
</script>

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
