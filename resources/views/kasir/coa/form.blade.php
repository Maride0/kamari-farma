@php
    $coa = $coa ?? null;
    $isEdit = $coa !== null;
    $isActive = old('is_active', $coa?->is_active ?? true);
    $openingBalance = $openingBalance ?? null;
    $openingAllowed = in_array(old('tipe', $coa?->tipe), ['asset', 'liability', 'equity'], true);
    $openingAmount = old('opening_amount', $openingBalance?->amount);
    $openingDate = old('opening_as_of_date', optional($openingBalance?->as_of_date)->toDateString());
    $openingNotes = old('opening_notes', $openingBalance?->notes);
@endphp

<div class="grid gap-6 lg:grid-cols-2">
    <div>
        <label class="text-sm font-semibold text-gray-700">Kode Akun</label>
        <input
            type="text"
            name="kode_akun"
            value="{{ old('kode_akun', $coa?->kode_akun) }}"
            {{ $isEdit ? 'readonly' : '' }}
            class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none {{ $isEdit ? 'text-gray-500' : '' }}"
        />
        @error('kode_akun')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-gray-700">Nama Akun</label>
        <input
            type="text"
            name="nama_akun"
            value="{{ old('nama_akun', $coa?->nama_akun) }}"
            class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
        />
        @error('nama_akun')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-gray-700">Tipe</label>
        <select
            name="tipe"
            class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
        >
            @foreach ($tipeOptions as $value => $label)
                <option value="{{ $value }}" @selected(old('tipe', $coa?->tipe) === $value)>
                    {{ $label }}
                </option>
            @endforeach
        </select>
        @error('tipe')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    @if ($hasIsActive)
        <div class="flex items-end">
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
        </div>
        @error('is_active')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    @endif
</div>

<div class="mt-6 rounded-lg border border-gray-200 bg-gray-50 p-4">
    <div class="text-sm font-semibold text-gray-800">Saldo Awal</div>
    @if (! $openingAllowed)
        <p class="mt-1 text-xs text-gray-500">Saldo Awal hanya untuk akun neraca (asset/liability/equity).</p>
    @endif
    <div class="mt-4 grid gap-4 md:grid-cols-3">
        <div>
            <label class="text-sm font-semibold text-gray-700">Tanggal Saldo</label>
            <input
                type="date"
                name="opening_as_of_date"
                value="{{ $openingDate }}"
                class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
                @if (! $openingAllowed) disabled @endif
            />
            @error('opening_as_of_date')
                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
            @enderror
        </div>
        <div>
            <label class="text-sm font-semibold text-gray-700">Nominal Saldo</label>
            <input
                type="text"
                name="opening_amount"
                value="{{ $openingAmount }}"
                placeholder="Rp 0"
                class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
                data-opening-amount
                @if (! $openingAllowed) disabled @endif
            />
            @error('opening_amount')
                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
            @enderror
        </div>
        <div>
            <label class="text-sm font-semibold text-gray-700">Catatan</label>
            <input
                type="text"
                name="opening_notes"
                value="{{ $openingNotes }}"
                class="mt-2 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 focus:border-gray-300 focus:outline-none"
                @if (! $openingAllowed) disabled @endif
            />
            @error('opening_notes')
                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
            @enderror
        </div>
    </div>
    @if ($openingBalance)
        <div class="mt-3 text-xs text-gray-500">
            Dibuat: {{ optional($openingBalance->created_at)->format('d-m-Y H:i') }}
            @if ($openingBalance->createdBy)
                oleh {{ $openingBalance->createdBy->name }}
            @endif
            @if ($openingBalance->updated_at)
                · Update terakhir: {{ optional($openingBalance->updated_at)->format('d-m-Y H:i') }}
                @if ($openingBalance->updatedBy)
                    oleh {{ $openingBalance->updatedBy->name }}
                @endif
            @endif
        </div>
    @endif
</div>

<script>
    (function () {
        const amountInput = document.querySelector('[data-opening-amount]');
        if (!amountInput || amountInput.disabled) {
            return;
        }

        const formatDigits = (value) => {
            const digits = value.replace(/[^0-9]/g, '');
            if (!digits) {
                return '';
            }
            return new Intl.NumberFormat('id-ID').format(Number(digits));
        };

        const syncFormat = () => {
            amountInput.value = formatDigits(amountInput.value);
        };

        syncFormat();
        amountInput.addEventListener('input', syncFormat);
        amountInput.addEventListener('blur', syncFormat);
    })();
</script>
