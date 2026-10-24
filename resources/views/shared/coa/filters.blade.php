<form method="GET" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    <div class="sm:col-span-2">
        <label for="coa-search" class="text-sm font-semibold text-slate-700">Cari akun</label>
        <input id="coa-search" name="q" value="{{ $search }}" maxlength="255" placeholder="Kode atau nama akun" class="mt-2 w-full rounded-lg border-slate-200 text-sm">
    </div>
    <div>
        <label for="coa-code-filter" class="text-sm font-semibold text-slate-700">Kode Akun</label>
        <input id="coa-code-filter" name="kode_akun" value="{{ $filters['kode_akun'] ?? '' }}" maxlength="20" placeholder="Contoh: 41" class="mt-2 w-full rounded-lg border-slate-200 text-sm">
    </div>
    <div>
        <label for="coa-type-filter" class="text-sm font-semibold text-slate-700">Jenis Akun</label>
        <select id="coa-type-filter" name="tipe" class="mt-2 w-full rounded-lg border-slate-200 text-sm">
            <option value="">Semua jenis</option>
            @foreach ($tipeOptions as $value => $label)<option value="{{ $value }}" @selected(($filters['tipe'] ?? '') === $value)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div>
        <label for="coa-header-filter" class="text-sm font-semibold text-slate-700">Header Akun</label>
        <select id="coa-header-filter" name="header_id" class="mt-2 w-full rounded-lg border-slate-200 text-sm">
            <option value="">Semua header</option>
            <option value="unassigned" @selected(($filters['header_id'] ?? '') === 'unassigned')>Belum terhubung ke header</option>
            @foreach ($headers as $header)<option value="{{ $header->id }}" @selected((string) ($filters['header_id'] ?? '') === (string) $header->id)>{{ $header->code }} — {{ $header->name }}</option>@endforeach
        </select>
    </div>
    <div>
        <label for="coa-status-filter" class="text-sm font-semibold text-slate-700">Status</label>
        <select id="coa-status-filter" name="status" class="mt-2 w-full rounded-lg border-slate-200 text-sm">
            <option value="">Semua status</option>
            @foreach (['aktif' => 'Aktif', 'nonaktif' => 'Nonaktif'] as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div>
        <label for="coa-sort" class="text-sm font-semibold text-slate-700">Urutkan</label>
        <select id="coa-sort" name="sort" class="mt-2 w-full rounded-lg border-slate-200 text-sm">
            @foreach (\App\Models\Coa::MASTER_SORTS as $value => $label)<option value="{{ $value }}" @selected(($filters['sort'] ?? 'code_asc') === $value)>{{ $label }}</option>@endforeach
        </select>
    </div>
    <div class="flex items-end gap-2">
        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Terapkan</button>
        <a href="{{ $resetUrl }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700">Reset</a>
    </div>
</form>
