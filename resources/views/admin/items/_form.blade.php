@php
    $item = $item ?? null;
    $isActive = old('is_active', $item?->is_active ?? true);
    $hargaValue = old('harga_default', $item?->harga_default ?? '');
    $satuans = $satuans ?? collect();
    $smallUnits = ['tablet', 'kaplet', 'kapsul', 'ml', 'unit'];
    $packagingUnits = ['strip', 'blister', 'box'];
    $containerUnits = ['botol', 'tube'];
    $isJasa = old('tipe_item', $item?->tipe_item) === 'jasa';
    $manualPosProtected = in_array($item?->id_item, ['JSA001', \App\Services\Kasir\RacikanPosComponentService::FEE_ITEM_ID], true);
    $defaultUnit = $item?->sellingUnit();
    $serviceUnitCode = $item?->sellingUnitCode()
        ?? ($item?->id_item === \App\Services\Kasir\RacikanPosComponentService::FEE_ITEM_ID ? 'jasa' : 'layanan');
    $utamaSelected = old('satuan_utama', $defaultUnit?->satuan?->kode ?? $item?->satuan ?? 'unit');
    $baseUnit = $item?->baseUnit();
    $stockUnitCode = $baseUnit?->satuan?->kode ?? ($item?->satuan ?? null);
    $otherRows = old('satuan_lainnya', []);
    $legacyUnits = ['strip', 'blister', 'box'];
    $smallUnits = ['tablet', 'kaplet', 'kapsul', 'ml', 'unit'];
    $legacyNotice = false;
    if (empty($otherRows) && $defaultUnit && $baseUnit && $defaultUnit->satuan_id !== $baseUnit->satuan_id) {
        $factorUtama = (int) $defaultUnit->factor_to_base;
        $baseCode = $baseUnit->satuan?->kode;
        $utamaCode = $defaultUnit->satuan?->kode;
        if (in_array($baseCode, $legacyUnits, true) && in_array($utamaCode, $smallUnits, true)) {
            $legacyNotice = true;
        } elseif (in_array($baseCode, $legacyUnits, true) && in_array($utamaCode, $legacyUnits, true)) {
            $legacyNotice = true;
        } else {
            $otherRows = [[
                'jumlah' => max(1, $factorUtama),
                'satuan' => $baseCode,
            ]];
        }
    }
@endphp

<div class="grid gap-6 lg:grid-cols-2">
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
                        @foreach ($satuans as $satuan)
                            <option value="{{ $satuan->kode }}" @selected($utamaSelected === $satuan->kode)>
                                {{ strtoupper($satuan->kode) }} - {{ $satuan->nama }}
                            </option>
                        @endforeach
                    </select>
                    @error('satuan_utama')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex items-center justify-end gap-2 pt-6">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                        data-add-equivalence
                    >
                        + Tambah Satuan Lainnya
                    </button>
                </div>
            </div>

            <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700">
                Satuan utama adalah satuan jual. Stok dicatat dalam satuan dasar.
            </div>

            <div class="mt-4 space-y-3" data-equivalence-rows>
                @php $rowIndex = 0; @endphp
                @foreach ($otherRows as $row)
                    <div class="flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">
                        <input
                            type="number"
                            min="1"
                            name="satuan_lainnya[{{ $rowIndex }}][jumlah]"
                            value="{{ $row['jumlah'] ?? 1 }}"
                            class="w-20 rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                        <select
                            name="satuan_lainnya[{{ $rowIndex }}][satuan]"
                            class="min-w-[160px] rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            data-satuan-kecil
                        >
                            @foreach ($satuans as $satuan)
                                <option value="{{ $satuan->kode }}" @selected(($row['satuan'] ?? '') === $satuan->kode)>
                                    {{ strtoupper($satuan->kode) }} - {{ $satuan->nama }}
                                </option>
                            @endforeach
                        </select>
                        <span class="text-slate-500">=</span>
                        <span class="text-slate-600">1</span>
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700" data-label-utama>{{ strtoupper($utamaSelected) }}</span>
                        <button type="button" class="ml-auto text-xs font-semibold text-red-600 hover:text-red-700" data-remove-row>
                            Hapus
                        </button>
                    </div>
                    @php $rowIndex++; @endphp
                @endforeach
            </div>
            <p class="mt-3 text-xs text-slate-500" data-row-helper>
                Satuan utama sudah satuan terkecil, tidak perlu satuan lainnya.
            </p>
            @if ($legacyNotice)
                <p class="mt-2 text-xs text-amber-600">
                    Konfigurasi satuan lama perlu diatur ulang.
                </p>
            @endif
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

    (function () {
        const wrapper = document.querySelector('[data-equivalence-rows]');
        const addButton = document.querySelector('[data-add-equivalence]');
        const utama = document.querySelector('[data-satuan-utama]');
        const helper = document.querySelector('[data-row-helper]');
        if (!wrapper || !addButton || !utama) return;

        const smallUnits = @json($smallUnits);
        const packagingUnits = @json($packagingUnits);
        const containerUnits = @json($containerUnits);

        const allowedKecil = (utamaValue) => {
            const utamaUpper = (utamaValue || '').toUpperCase();
            if (smallUnits.includes(utamaValue)) {
                return [];
            }
            if (packagingUnits.map((u) => u.toUpperCase()).includes(utamaUpper)) {
                return smallUnits;
            }
            if (containerUnits.map((u) => u.toUpperCase()).includes(utamaUpper)) {
                return ['ml', 'unit'];
            }
            return smallUnits;
        };

        const renderUtamaLabel = () => {
            wrapper.querySelectorAll('[data-label-utama]').forEach((node) => {
                node.textContent = (utama.value || '').toUpperCase();
            });
        };

        const refreshOptions = () => {
            const selectedMain = utama.value;
            const allowed = allowedKecil(selectedMain);
            const used = Array.from(wrapper.querySelectorAll('[data-satuan-kecil]'))
                .map((select) => select.value);
            wrapper.querySelectorAll('[data-satuan-kecil]').forEach((select) => {
                const available = allowed.filter((unit) => !used.includes(unit) || unit === select.value);
                Array.from(select.options).forEach((option) => {
                    const isMain = option.value === selectedMain;
                    const isDuplicate = used.includes(option.value) && option.value !== select.value;
                    const isAllowed = allowed.length === 0 ? false : allowed.includes(option.value);
                    option.disabled = isMain || isDuplicate || !isAllowed;
                });
                const invalid = !allowed.includes(select.value)
                    || select.value === selectedMain
                    || used.filter((unit) => unit === select.value).length > 1;
                if (invalid && available.length > 0) {
                    select.value = available[0];
                }
            });
            const disableRows = allowed.length === 0;
            addButton.disabled = disableRows;
            addButton.classList.toggle('opacity-50', disableRows);
            if (helper) {
                helper.classList.toggle('hidden', !disableRows);
            }
            wrapper.classList.toggle('hidden', disableRows);
            wrapper.querySelectorAll('input, select, button').forEach((el) => {
                if (el.dataset.removeRow !== undefined) {
                    el.disabled = disableRows;
                }
                if (el.tagName === 'INPUT' || el.tagName === 'SELECT') {
                    el.disabled = disableRows;
                }
            });
        };

        const bindRow = (row) => {
            const remove = row.querySelector('[data-remove-row]');
            const select = row.querySelector('[data-satuan-kecil]');
            if (remove) {
                remove.addEventListener('click', () => {
                    row.remove();
                    refreshOptions();
                });
            }
            if (select) {
                select.addEventListener('change', refreshOptions);
            }
        };

        addButton.addEventListener('click', () => {
            if (addButton.disabled) {
                return;
            }
            const index = wrapper.children.length;
            const row = document.createElement('div');
            row.className = 'flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm';
            row.innerHTML = `
                <input type="number" min="1" name="satuan_lainnya[${index}][jumlah]" value="1" class="w-20 rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                <select name="satuan_lainnya[${index}][satuan]" class="min-w-[160px] rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" data-satuan-kecil>
                    @foreach ($satuans as $satuan)
                        <option value="{{ $satuan->kode }}">{{ strtoupper($satuan->kode) }} - {{ $satuan->nama }}</option>
                    @endforeach
                </select>
                <span class="text-slate-500">=</span>
                <span class="text-slate-600">1</span>
                <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700" data-label-utama>{{ strtoupper($utamaSelected) }}</span>
                <button type="button" class="ml-auto text-xs font-semibold text-red-600 hover:text-red-700" data-remove-row>Hapus</button>
            `;
            wrapper.appendChild(row);
            bindRow(row);
            renderUtamaLabel();
            const allowed = allowedKecil(utama.value);
            const select = row.querySelector('[data-satuan-kecil]');
            if (select && allowed.length > 0) {
                select.value = allowed.find((unit) => {
                    return !Array.from(wrapper.querySelectorAll('[data-satuan-kecil]')).some((other) => other !== select && other.value === unit);
                }) || allowed[0];
            }
            refreshOptions();
        });

        wrapper.querySelectorAll(':scope > div').forEach(bindRow);
        utama.addEventListener('change', () => {
            renderUtamaLabel();
            refreshOptions();
        });
        renderUtamaLabel();
        refreshOptions();
    })();
</script>
