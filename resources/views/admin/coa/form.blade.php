@php
    $coa = $coa ?? null;
    $isEdit = $coa !== null;
    $isActive = old('is_active', $coa?->is_active ?? true);
@endphp

<div class="grid gap-6 lg:grid-cols-2">
    <div>
        <label class="text-sm font-semibold text-slate-700">Kode Akun</label>
        <input
            type="text"
            name="kode_akun"
            value="{{ old('kode_akun', $coa?->kode_akun) }}"
            {{ $isEdit ? 'readonly' : '' }}
            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none {{ $isEdit ? 'text-slate-500' : '' }}"
        />
        @error('kode_akun')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-slate-700">Nama Akun</label>
        <input
            type="text"
            name="nama_akun"
            value="{{ old('nama_akun', $coa?->nama_akun) }}"
            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
        />
        @error('nama_akun')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    <div>
        <label class="text-sm font-semibold text-slate-700">Tipe</label>
        <select
            name="tipe"
            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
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

    @if (($headers ?? collect())->isNotEmpty())
        <div>
            <label class="text-sm font-semibold text-slate-700">Header Akun</label>
            <select
                name="header_id"
                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
            >
                <option value="">Pilih header</option>
                @foreach ($headers as $header)
                    <option value="{{ $header->id }}" @selected((int) old('header_id', $coa?->header_id) === $header->id)>
                        {{ $header->code }} - {{ $header->name }}
                    </option>
                @endforeach
            </select>
            @error('header_id')
                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
            @enderror
        </div>
    @endif

    <div>
        <label class="text-sm font-semibold text-slate-700">Status</label>
        <select
            name="status"
            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
        >
            @foreach (['aktif' => 'Aktif', 'nonaktif' => 'Nonaktif'] as $value => $label)
                <option value="{{ $value }}" @selected(old('status', $coa?->status ?? 'aktif') === $value)>
                    {{ $label }}
                </option>
            @endforeach
        </select>
        @error('status')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    </div>

    @if ($hasIsActive)
        <div class="flex items-end">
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
        </div>
        @error('is_active')
            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
        @enderror
    @endif
</div>
