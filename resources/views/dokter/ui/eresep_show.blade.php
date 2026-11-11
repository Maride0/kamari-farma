@extends('dokter.ui.layout')

@section('content')
    @php
        $status = $eresep->status_eresep ?? 'draft';
        $items = $eresep->items ?? collect();
        $pasien = $eresep->pasien ?? $eresep->rme?->pasien;
        $displayName = $pasien?->nama_pasien ?? $pasien?->id_pasien ?? '-';
        $formatRacikanQuantity = static function ($value, bool $localized = false): string {
            $number = (string) $value;
            $number = str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;

            return $localized ? str_replace('.', ',', $number) : $number;
        };
        $isFinal = $status === 'final';
        $editable = ! $isFinal
            && $eresep->rme?->status_rme === \App\Models\Rme::STATUS_CLAIMED
            && $eresep->rme?->id_dokter === $dokter->id_dokter;
        if ($editable && session()->hasOldInput('ordinary_items_submitted')) {
            $items = collect(old('items', []))->map(fn ($row) => new \App\Models\EResepItem(array_merge($row, ['nama_item_snapshot' => $row['nama_item'] ?? null])));
        }
    @endphp

    <x-ui.page-header title="e-Resep" subtitle="Pasien: {{ $displayName }} · e-Resep ID: {{ $eresep->id_eresep }}">
        <x-slot name="actions">
            @if ($isFinal)
                <x-ui.badge variant="success">FINAL</x-ui.badge>
                <x-ui.button tag="a" href="{{ route('dokter.ui.eresep.print', $eresep) }}" target="_blank" rel="noopener">Cetak Resep</x-ui.button>
            @else
                <x-ui.badge variant="warning">DRAFT</x-ui.badge>
            @endif
        </x-slot>
    </x-ui.page-header>

    <div class="mb-6">
        @if ($eresep->id_rme)
            <x-ui.button tag="a" variant="ghost" href="{{ route('dokter.ui.rme.show', $eresep->id_rme) }}">
                ← Kembali ke RME
            </x-ui.button>
        @else
            <x-ui.button tag="a" variant="ghost" href="{{ route('dokter.ui.eresep.index') }}">
                ← Kembali ke Daftar e-Resep
            </x-ui.button>
        @endif
    </div>

    @if ($isFinal)
        <x-ui.card class="mb-6">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Tanggal Resep</p>
                    <p class="mt-2 text-slate-900">{{ $eresep->tgl_eresep?->format('d F Y') ?? '-' }}</p>
                </div>
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Catatan Resep</p>
                    <p class="mt-2 whitespace-pre-wrap text-slate-900">{{ $eresep->catatan ?? '-' }}</p>
                </div>
            </div>
        </x-ui.card>
    @endif

    @if ($editable)
        <form data-numeric-wheel-guard id="eresep-form" class="space-y-6" method="POST" action="{{ route('dokter.ui.eresep.update', $eresep) }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="ordinary_items_submitted" value="1">
            <input type="hidden" name="draft_revision" value="{{ old('draft_revision', app(\App\Services\EResepService::class)->draftRevision($eresep)) }}">

            <x-ui.card>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="block text-sm font-semibold text-slate-900">Tanggal Resep</label>
                        <input
                            type="date"
                            name="tgl_eresep"
                            value="{{ old('tgl_eresep', $eresep->tgl_eresep?->format('Y-m-d') ?? now()->format('Y-m-d')) }}"
                            class="mt-2 w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                        />
                        @error('tgl_eresep')
                            <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-slate-900">Catatan Resep</label>
                        <textarea
                            name="catatan"
                            class="mt-2 w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                            rows="2"
                            placeholder="Catatan tambahan untuk resep..."
                        >{{ old('catatan', $eresep->catatan) }}</textarea>
                        @error('catatan')
                            <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </x-ui.card>

            <x-ui.card class="p-0">
                <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">Daftar Obat</h2>
                        <p class="mt-1 text-xs text-slate-500">Cari obat berdasarkan nama. Baris kosong akan diabaikan.</p>
                    </div>
                    <x-ui.button type="button" id="add-row" variant="secondary" size="sm">
                        <span>+</span>
                        Tambah Obat
                    </x-ui.button>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Obat</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Satuan</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Jumlah</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">DOSIS / SATUAN</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Aturan Pakai</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Catatan</th>
                                <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="items-body" class="divide-y divide-slate-100 bg-white">
                            @forelse ($items as $index => $item)
                                <tr class="hover:bg-slate-50 transition-colors">
                                    <td class="px-6 py-4">
                                        <div class="space-y-2">
                                            <div class="relative">
                                                <input
                                                    type="text"
                                                    name="items[{{ $index }}][nama_item]"
                                                    value="{{ old("items.$index.nama_item", $item->nama_item_snapshot ?? $item->item?->nama_item) }}"
                                                    placeholder="Cari nama obat"
                                                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                                    data-item-input
                                                />
                                                <p class="mt-1 hidden text-xs font-medium text-red-600" data-row-error></p>
                                                <input
                                                    type="hidden"
                                                    name="items[{{ $index }}][id]"
                                                    value="{{ old("items.$index.id", $item->id) }}"
                                                    data-item-row-id
                                                />
                                                <input
                                                    type="hidden"
                                                    name="items[{{ $index }}][id_item]"
                                                    value="{{ old("items.$index.id_item", $item->id_item) }}"
                                                    data-item-id
                                                />
                                                <div
                                                    class="item-results absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                                                ></div>
                                            </div>
                                            <input
                                                type="text"
                                                value="{{ $item->id_item }}"
                                                class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-500"
                                                readonly
                                            />
                                        </div>
                                        @error("items.$index.id_item")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <span class="text-xs font-semibold uppercase text-slate-600" data-satuan-display>
                                            {{ strtoupper($item->satuan_snapshot ?: ($item->item?->prescriptionUnitCode() ?? '-')) }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="number"
                                            min="1"
                                            name="items[{{ $index }}][qty]"
                                            value="{{ old("items.$index.qty", $item->qty) }}"
                                            class="w-24 rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="1"
                                        />
                                        @error("items.$index.qty")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="text"
                                            name="items[{{ $index }}][dosis]"
                                            value="{{ old("items.$index.dosis", $item->dosis) }}"
                                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="Dosis"
                                        />
                                        <p class="mt-1 text-xs text-slate-500">{{ \App\View\PrescriptionDose::format(old("items.$index.dosis", $item->dosis), old("items.$index.satuan_snapshot", $item->satuan_snapshot)) }}</p>
                                        @error("items.$index.dosis")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="text"
                                            name="items[{{ $index }}][aturan_pakai]"
                                            value="{{ old("items.$index.aturan_pakai", $item->aturan_pakai) }}"
                                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="Aturan pakai"
                                        />
                                        @error("items.$index.aturan_pakai")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4">
                                        <input
                                            type="text"
                                            name="items[{{ $index }}][catatan_item]"
                                            value="{{ old("items.$index.catatan_item", $item->catatan_item) }}"
                                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                            placeholder="Catatan"
                                        />
                                        @error("items.$index.catatan_item")
                                            <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                                        @enderror
                                    </td>
                                    <td class="px-6 py-4 text-right">
                                        <button
                                            type="button"
                                            class="remove-row inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 transition-all hover:bg-red-100 hover:shadow-sm active:scale-[0.98]"
                                        >
                                            Hapus
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="px-6 py-8 text-center text-slate-500" colspan="7">
                                        <div class="text-sm">Belum ada obat. Klik "Tambah Obat" untuk menambahkan.</div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-ui.card>

        </form>

        <x-ui.card class="space-y-5">
            <div class="flex items-start justify-between gap-4 border-b border-slate-200 pb-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Obat Racikan</h2>
                    <p class="mt-1 text-xs text-slate-500">Tuliskan hasil racikan dan bahan secara klinis. Simpan satu racikan sebelum mengubah racikan lain. Harga dan stok ditentukan di proses kasir.</p>
                </div>
            </div>

            @foreach ($eresep->racikans as $racikan)
                <form method="POST" action="{{ route('dokter.ui.eresep.racikan.update', [$eresep, $racikan]) }}" class="racikan-form rounded-lg border border-slate-200 bg-slate-50 p-4" data-numeric-wheel-guard data-racikan-form data-racikan-id="{{ $racikan->id_racikan }}">
                    @csrf
                    @method('PUT')
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="lg:col-span-2">
                            <label class="block text-sm font-semibold text-slate-900">Nama Racikan</label>
                            <input name="nama_racikan" value="{{ $racikan->nama_racikan }}" required maxlength="150" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                        </div>
                        <div class="lg:col-span-2">
                            <label for="racikan-qty-{{ $racikan->id_racikan }}" class="block text-sm font-semibold text-slate-900">Jumlah Racikan</label>
                            <div class="mt-2 flex items-center gap-2">
                                <input id="racikan-qty-{{ $racikan->id_racikan }}" type="number" step="0.001" min="0.001" name="qty_hasil" value="{{ $formatRacikanQuantity($racikan->qty_hasil) }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                                <span class="text-sm text-slate-700">bungkus</span>
                                <input type="hidden" name="satuan_hasil_snapshot" value="bungkus" />
                            </div>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-sm font-semibold text-slate-900">Aturan Pakai</label>
                            <input name="aturan_pakai" value="{{ $racikan->aturan_pakai }}" maxlength="150" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-sm font-semibold text-slate-900">Catatan</label>
                            <input name="catatan" value="{{ $racikan->catatan }}" maxlength="5000" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                        </div>
                    </div>
                    <div class="mt-5">
                        <div class="mb-2 flex items-center justify-between">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-600">Bahan Racikan</h3>
                            <button type="button" data-add-ingredient class="text-xs font-semibold text-blue-700 hover:text-blue-900">+ Tambah Bahan</button>
                        </div>
                        <div class="space-y-3" data-ingredients>
                            @foreach ($racikan->ingredients as $ingredientIndex => $ingredient)
                                @include('dokter.ui._racikan_ingredient_row', ['ingredient' => $ingredient, 'index' => $ingredientIndex, 'outputUnit' => $racikan->satuan_hasil_snapshot])
                            @endforeach
                        </div>
                    </div>
                    <p data-racikan-cancel-status role="status" class="mt-3 text-xs text-slate-600"></p>
                    <div class="mt-4 flex items-center justify-end gap-2">
                        <button type="button" data-cancel-racikan-changes class="inline-flex items-center rounded-lg border border-slate-300 px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100">Batalkan Perubahan</button>
                        <button type="submit" class="inline-flex items-center rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white hover:bg-blue-700">Simpan Racikan</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('dokter.ui.eresep.racikan.destroy', [$eresep, $racikan]) }}" class="-mt-3 text-right" data-racikan-delete="{{ $racikan->id_racikan }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="text-xs font-semibold text-red-600 hover:text-red-800">Hapus Racikan</button>
                </form>
            @endforeach

            <details data-add-racikan>
                <summary class="cursor-pointer text-sm font-semibold text-blue-700">+ Tambah Racikan</summary>
            <form method="POST" action="{{ route('dokter.ui.eresep.racikan.store', $eresep) }}" class="mt-3 rounded-lg border-2 border-dashed border-slate-300 p-4" data-numeric-wheel-guard data-racikan-form>
                @csrf
                <h3 class="text-sm font-semibold text-slate-900">Tambah Racikan</h3>
                <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="lg:col-span-2"><label class="block text-sm font-semibold text-slate-900">Nama Racikan</label><input name="nama_racikan" required maxlength="150" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /></div>
                    <div class="lg:col-span-2">
                        <label for="new-racikan-qty" class="block text-sm font-semibold text-slate-900">Jumlah Racikan</label>
                        <div class="mt-2 flex items-center gap-2">
                            <input id="new-racikan-qty" type="number" step="0.001" min="0.001" name="qty_hasil" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                            <span class="text-sm text-slate-700">bungkus</span>
                            <input type="hidden" name="satuan_hasil_snapshot" value="bungkus" />
                        </div>
                    </div>
                    <div class="sm:col-span-2"><label class="block text-sm font-semibold text-slate-900">Aturan Pakai</label><input name="aturan_pakai" maxlength="150" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /></div>
                    <div class="sm:col-span-2"><label class="block text-sm font-semibold text-slate-900">Catatan</label><input name="catatan" maxlength="5000" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" /></div>
                </div>
                <div class="mt-5 flex items-center justify-between"><h3 class="text-xs font-semibold uppercase tracking-wide text-slate-600">Bahan Racikan</h3><button type="button" data-add-ingredient class="text-xs font-semibold text-blue-700">+ Tambah Bahan</button></div>
                <div class="mt-3 space-y-3" data-ingredients>
                    @include('dokter.ui._racikan_ingredient_row', ['ingredient' => null, 'index' => 0])
                </div>
                <div class="mt-4 flex justify-end gap-3"><button type="button" data-cancel-racikan class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-semibold text-slate-700">Batal</button><button type="submit" class="inline-flex items-center rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white hover:bg-blue-700">Tambah Racikan</button></div>
            </form>
            </details>
        </x-ui.card>

        <div class="flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 pt-6">
            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="submit"
                    form="eresep-form"
                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition-all hover:bg-slate-50 hover:shadow-md active:scale-[0.98]"
                >
                    💾 Simpan Draft
                </button>
                <p class="text-xs text-slate-500">Perubahan akan tersimpan sebagai draft</p>
            </div>
        </div>

        <div class="mt-6 border-t border-slate-200 pt-6">
            <form
                method="POST"
                action="{{ route('dokter.ui.eresep.finalize', $eresep) }}"
                id="eresep-finalize-form"
                onsubmit="return confirm('⚠️ PERINGATAN: Finalisasi e-Resep tidak dapat dibatalkan.\n\nApakah Anda yakin ingin memfinalisasi e-Resep ini? Pastikan semua obat sudah benar.')"
            >
                @csrf
                <div class="rounded-lg border-2 border-blue-200 bg-blue-50 p-4">
                    <div class="flex items-start gap-3">
                        <x-ui.button type="submit">
                            ✓ Finalisasi e-Resep
                        </x-ui.button>
                        <div class="flex-1">
                            <p class="text-sm font-semibold text-blue-900">Finalisasi e-Resep</p>
                            <p class="mt-1 text-xs text-blue-700">
                                Setelah difinalisasi, e-Resep tidak dapat diubah lagi. Pastikan semua obat dan jumlah sudah benar sebelum memfinalisasi.
                            </p>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    @else
        <x-ui.card class="p-0">
            <div class="border-b border-slate-200 px-6 py-4">
                <h2 class="text-sm font-semibold text-slate-900">Daftar Obat</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Obat</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Satuan</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Jumlah</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">DOSIS / SATUAN</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Aturan Pakai</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Catatan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        @forelse ($items as $item)
                                <tr class="hover:bg-slate-50 transition-colors">
                                    <td class="px-6 py-4">
                                        <div class="font-semibold text-slate-900">{{ $item->nama_item_snapshot ?? $item->item?->nama_item ?? '-' }}</div>
                                        <div class="mt-1 text-xs text-slate-500">ID: {{ $item->id_item }}</div>
                                    </td>
                                    <td class="px-6 py-4 text-slate-700">{{ strtoupper($item->satuan_snapshot ?: ($item->item?->prescriptionUnitCode() ?? '-')) }}</td>
                                    <td class="px-6 py-4 text-slate-700">{{ $item->qty }}</td>
                                    <td class="px-6 py-4 text-slate-700">{{ \App\View\PrescriptionDose::format($item->dosis, $item->satuan_snapshot) }}</td>
                                    <td class="px-6 py-4 text-slate-700">{{ $item->aturan_pakai ?? '-' }}</td>
                                    <td class="px-6 py-4 text-slate-700">{{ $item->catatan_item ?? '-' }}</td>
                                </tr>
                        @empty
                            <tr>
                                <td class="px-6 py-8 text-center text-slate-500" colspan="6">
                                    <div class="text-sm">Tidak ada obat dalam resep ini.</div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-ui.card>

        @if ($eresep->racikans->isNotEmpty())
            <x-ui.card class="mt-6">
                <h2 class="text-sm font-semibold text-slate-900">Obat Racikan</h2>
                <div class="mt-4 space-y-4">
                    @foreach ($eresep->racikans as $racikan)
                        <div class="rounded-lg border border-slate-200 bg-slate-50 p-4">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <h3 class="font-semibold text-slate-900">{{ $racikan->nama_racikan }}</h3>
                                <span class="text-sm text-slate-700">Jumlah Racikan: {{ $formatRacikanQuantity($racikan->qty_hasil, true) }} {{ $racikan->satuan_hasil_snapshot }}</span>
                            </div>
                            <p class="mt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Komposisi per {{ $racikan->satuan_hasil_snapshot }}:</p>
                            <ul class="mt-1 space-y-1 text-sm text-slate-700">
                                @foreach ($racikan->ingredients as $ingredient)
                                    @php $clinical = \App\View\RacikanPresentation::structured($ingredient->setRelation('racikan', $racikan)); @endphp
                                    <li class="break-words py-1">
                                        <p class="font-medium">{{ $ingredient->nama_item_snapshot ?: ($ingredient->item?->nama_item ?? '-') }}</p>
                                        @if ($clinical)
                                            <p>Dosis per {{ ucfirst($clinical['output_unit']) }}: {{ $clinical['dose'] }}</p>
                                            <p class="text-xs text-slate-500">Kekuatan Obat: {{ $clinical['strength'] }}</p>
                                            <p>Setara: {{ $clinical['equivalent'] }} per {{ $clinical['output_unit'] }}</p>
                                        @else
                                            <p>{{ \App\View\RacikanPresentation::number($ingredient->qty) }} {{ $ingredient->satuan_snapshot ?: '-' }} per {{ $racikan->satuan_hasil_snapshot }}</p>
                                        @endif
                                        @if (filled($ingredient->dosis))<p class="text-xs text-slate-500">Catatan Bahan: {{ $ingredient->dosis }}</p>@endif
                                        @if (filled($ingredient->catatan_item))<p class="text-xs text-slate-500">Catatan: {{ $ingredient->catatan_item }}</p>@endif
                                    </li>
                                @endforeach
                            </ul>
                            <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                                <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Aturan Pakai</dt><dd class="mt-1 whitespace-pre-wrap text-slate-700">{{ $racikan->aturan_pakai ?: '-' }}</dd></div>
                                <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Catatan</dt><dd class="mt-1 whitespace-pre-wrap text-slate-700">{{ $racikan->catatan ?: '-' }}</dd></div>
                            </dl>
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        @endif

        @if (! $isFinal)
            <p class="mt-6 text-sm text-slate-600">RME tidak sedang diperiksa. e-Resep hanya dapat dilihat.</p>
        @endif
    @endif

    @if ($editable)
        <template id="racikan-ingredient-template">
            @include('dokter.ui._racikan_ingredient_row', ['ingredient' => null, 'index' => '__INDEX__', 'outputUnit' => 'bungkus'])
        </template>
        <script src="{{ asset('js/racikan-clinical-entry.js') }}" data-item-search-url="{{ route('dokter.ui.items.racikan-search') }}" defer></script>
        <template id="row-template">
            <tr class="hover:bg-slate-50 transition-colors">
                <td class="px-6 py-4">
                    <div class="space-y-2">
                        <div class="relative">
                            <input
                                type="text"
                                name="__NAME__[nama_item]"
                                placeholder="Cari nama obat"
                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                data-item-input
                            />
                            <p class="mt-1 hidden text-xs font-medium text-red-600" data-row-error></p>
                            <input type="hidden" name="__NAME__[id]" value="" data-item-row-id />
                            <input type="hidden" name="__NAME__[id_item]" value="" data-item-id />
                            <div
                                class="item-results absolute z-10 mt-1 hidden w-full rounded-lg border border-slate-200 bg-white shadow-lg"
                            ></div>
                        </div>
                        <input
                            type="text"
                            placeholder="ID Item"
                            class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-500"
                            readonly
                        />
                    </div>
                </td>
                <td class="px-6 py-4">
                    <span class="text-xs font-semibold uppercase text-slate-600" data-satuan-display>-</span>
                </td>
                <td class="px-6 py-4">
                    <input
                        type="number"
                        min="1"
                        name="__NAME__[qty]"
                        value="1"
                        placeholder="1"
                        class="w-24 rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4">
                    <input
                        type="text"
                        name="__NAME__[dosis]"
                        placeholder="Dosis"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4">
                    <input
                        type="text"
                        name="__NAME__[aturan_pakai]"
                        placeholder="Aturan pakai"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4">
                    <input
                        type="text"
                        name="__NAME__[catatan_item]"
                        placeholder="Catatan"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                    />
                </td>
                <td class="px-6 py-4 text-right">
                    <button
                        type="button"
                        class="remove-row inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 transition-all hover:bg-red-100 hover:shadow-sm active:scale-[0.98]"
                    >
                        Hapus
                    </button>
                </td>
            </tr>
        </template>

        <script>
            (function () {
                const form = document.getElementById('eresep-form');
                const body = document.getElementById('items-body');
                const addButton = document.getElementById('add-row');
                const template = document.getElementById('row-template');
                const searchUrl = "{{ route('dokter.ui.items.search') }}";
                const extractIndex = (name) => {
                    const match = name.match(/items\[(\d+)]/);
                    return match ? Number(match[1]) : null;
                };
                const getNextIndex = () => {
                    if (!body) {
                        return 0;
                    }
                    const inputs = body.querySelectorAll('input[name^="items["]');
                    let maxIndex = -1;
                    inputs.forEach((input) => {
                        const idx = extractIndex(input.name || '');
                        if (idx !== null && idx > maxIndex) {
                            maxIndex = idx;
                        }
                    });
                    return maxIndex + 1;
                };
                let index = getNextIndex();

                const attachSearch = (row) => {
                    const input = row.querySelector('[data-item-input]');
                    const hidden = row.querySelector('[data-item-id]');
                    const results = row.querySelector('.item-results');
                    const idDisplay = row.querySelector('input[readonly]');
                    const error = row.querySelector('[data-row-error]');

                    if (!input || !hidden || !results) {
                        return;
                    }

                    let timer = null;

                    const renderResults = (items) => {
                        results.innerHTML = '';
                        if (!items.length) {
                            const empty = document.createElement('div');
                            empty.className = 'px-3 py-2 text-xs text-slate-500';
                            empty.textContent = 'Tidak ada hasil';
                            results.appendChild(empty);
                            return;
                        }

                        items.forEach((item) => {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.className = 'block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50';
                            button.textContent = item.nama_item;
                            button.dataset.id = item.id_item;
                            button.dataset.label = item.nama_item;
                            button.dataset.satuan = item.satuan || '';
                            results.appendChild(button);
                        });
                    };

                    const hideResults = () => {
                        results.classList.add('hidden');
                    };

                    const showResults = () => {
                        results.classList.remove('hidden');
                    };

                    const fetchResults = (query) => {
                        fetch(`${searchUrl}?q=${encodeURIComponent(query)}`)
                            .then((response) => (response.ok ? response.json() : []))
                            .then((payload) => {
                                const items = Array.isArray(payload) ? payload : payload.data || [];
                                renderResults(items);
                                showResults();
                            })
                            .catch(() => {
                                renderResults([]);
                                showResults();
                            });
                    };

                    input.addEventListener('input', () => {
                        hidden.value = '';
                        if (idDisplay) {
                            idDisplay.value = '';
                        }
                        const satuanDisplay = row.querySelector('[data-satuan-display]');
                        if (satuanDisplay) {
                            satuanDisplay.textContent = '-';
                        }
                        if (error) {
                            error.textContent = '';
                            error.classList.add('hidden');
                        }
                        const query = input.value.trim();
                        if (!query) {
                            results.innerHTML = '';
                            hideResults();
                            return;
                        }
                        if (timer) {
                            clearTimeout(timer);
                        }
                        timer = setTimeout(() => fetchResults(query), 250);
                    });

                    input.addEventListener('focus', () => {
                        if (results.innerHTML.trim()) {
                            showResults();
                        }
                    });

                    input.addEventListener('blur', () => {
                        setTimeout(hideResults, 150);
                    });

                    results.addEventListener('click', (event) => {
                        const target = event.target.closest('button');
                        if (!target) {
                            return;
                        }
                        input.value = target.dataset.label || target.textContent.trim();
                        hidden.value = target.dataset.id || '';
                        if (idDisplay) {
                            idDisplay.value = target.dataset.id || '';
                        }
                        const satuanDisplay = row.querySelector('[data-satuan-display]');
                        if (satuanDisplay) {
                            const value = (target.dataset.satuan || '').toUpperCase();
                            satuanDisplay.textContent = value || '-';
                        }
                        if (error) {
                            error.textContent = '';
                            error.classList.add('hidden');
                        }
                        hideResults();
                    });
                };

                const attachRemoveHandler = (row) => {
                    const button = row.querySelector('.remove-row');
                    if (button) {
                        button.addEventListener('click', () => row.remove());
                    }
                };

                if (body) {
                    body.querySelectorAll('tr').forEach((row) => {
                        attachRemoveHandler(row);
                        attachSearch(row);
                    });
                }

                if (addButton && body && template) {
                    addButton.addEventListener('click', () => {
                        body.querySelectorAll('tr').forEach((row) => {
                            if (!row.querySelector('input')) {
                                row.remove();
                            }
                        });
                        const clone = template.content.cloneNode(true);
                        const row = clone.querySelector('tr');
                        row.innerHTML = row.innerHTML.replaceAll('__NAME__', `items[${index}]`);
                        index += 1;
                        body.appendChild(row);
                        attachRemoveHandler(row);
                        attachSearch(row);
                    });
                }

                if (form) {
                    form.addEventListener('submit', (event) => {
                        const rows = body ? Array.from(body.querySelectorAll('tr')) : [];
                        let hasError = false;
                        rows.forEach((row) => {
                            const idItem = row.querySelector('input[name*="[id_item]"]');
                            const qty = row.querySelector('input[name*="[qty]"]');
                            const name = row.querySelector('input[name*="[nama_item]"]');
                            const dosis = row.querySelector('input[name*="[dosis]"]');
                            const aturan = row.querySelector('input[name*="[aturan_pakai]"]');
                            const catatan = row.querySelector('input[name*="[catatan_item]"]');
                            const error = row.querySelector('[data-row-error]');
                            const hasContent = [name, qty, dosis, aturan, catatan]
                                .some((field) => field && field.value.trim() !== '');
                            if (hasContent && idItem && idItem.value.trim() === '') {
                                hasError = true;
                                if (error) {
                                    error.textContent = 'Pilih obat dari hasil pencarian.';
                                    error.classList.remove('hidden');
                                }
                            } else if (error) {
                                error.textContent = '';
                                error.classList.add('hidden');
                            }
                        });
                        if (hasError) {
                            event.preventDefault();
                        }
                    });
                }
            })();
        </script>

        <script>
            (function () {
                const draftForm = document.getElementById('eresep-form');
                const finalizeForm = document.getElementById('eresep-finalize-form');
                if (!draftForm || !finalizeForm) {
                    return;
                }
                finalizeForm.addEventListener('submit', () => {
                    finalizeForm.querySelectorAll('input[data-clone]').forEach((input) => input.remove());
                    const data = new FormData(draftForm);
                    data.forEach((value, key) => {
                        if (key === '_token' || key === '_method') {
                            return;
                        }
                        const hidden = document.createElement('input');
                        hidden.type = 'hidden';
                        hidden.name = key;
                        hidden.value = value;
                        hidden.setAttribute('data-clone', '1');
                        finalizeForm.appendChild(hidden);
                    });
                });
            })();
        </script>
    @endif
    @if ($editable)
        <p id="draft-action-error" role="alert" class="mt-4 hidden text-sm text-red-700"></p>
        <script>
            (() => {
                const ordinary = document.getElementById('eresep-form');
                const racikans = Array.from(document.querySelectorAll('[data-racikan-form]'));
                const fingerprint = form => JSON.stringify(Array.from(new FormData(form).entries()));
                const persistedForms = new Map(racikans.filter(form => form.dataset.racikanId).map(form => {
                    const snapshot = form.cloneNode(true);
                    snapshot.reset();
                    return [form, snapshot];
                }));
                const baseline = new Map(racikans.map(form => [form, fingerprint(persistedForms.get(form) || form)]));
                const feedback = document.getElementById('draft-action-error');
                let busy = false;
                const showError = message => {
                    feedback.textContent = message;
                    feedback.classList.remove('hidden');
                    feedback.scrollIntoView({block: 'center'});
                };
                const dirtyOthers = (form, deletingId) => racikans.filter(other =>
                    other !== form && (!deletingId || other.dataset.racikanId !== deletingId) && fingerprint(other) !== baseline.get(other));
                const labels = forms => forms.map(form => {
                    const name = (persistedForms.get(form) || form).querySelector('[name="nama_racikan"]')?.value || 'Racikan baru';
                    return form.dataset.racikanId ? `“${name}” (${form.dataset.racikanId})` : `“${name}”`;
                }).join(', ');
                persistedForms.forEach((snapshot, form) => {
                    // Delegate to the stable form: its restored children need fresh clinical handlers.
                    form.addEventListener('click', event => {
                        if (!event.target.closest('[data-cancel-racikan-changes]') || busy) return;
                        form.replaceChildren(...snapshot.cloneNode(true).childNodes);
                        form.dispatchEvent(new Event('racikan:restored'));
                        form.querySelector('[data-racikan-cancel-status]').textContent = 'Perubahan racikan ini dibatalkan. Perubahan racikan lain tetap tersedia.';
                        feedback.textContent = '';
                        feedback.classList.add('hidden');
                    });
                });
                const actions = [...racikans, ...document.querySelectorAll('[data-racikan-delete]')];
                actions.forEach(form => form.addEventListener('submit', async event => {
                    event.preventDefault();
                    // Confirm deletion before submitting either draft or racikan changes.
                    if (form.dataset.racikanDelete && !confirm('Hapus racikan ini?')) return;
                    if (busy) return;
                    const others = dirtyOthers(form, form.dataset.racikanDelete);
                    if (others.length) {
                        showError(`Perubahan belum disimpan pada ${labels(others)}. Gunakan “Batalkan Perubahan” pada racikan tersebut sebelum menyimpan ini, atau batalkan perubahan ini lalu simpan racikan lainnya. Tidak ada perubahan yang dibuang otomatis.`);
                        return;
                    }
                    if (!ordinary.reportValidity() || !form.reportValidity()) return;
                    const data = new FormData(form);
                    new FormData(ordinary).forEach((value, key) => {
                        if (key !== '_token' && key !== '_method') {
                            const bracket = key.indexOf('[');
                            const nested = bracket < 0 ? `draft[${key}]` : `draft[${key.slice(0, bracket)}]${key.slice(bracket)}`;
                            data.append(nested, value);
                        }
                    });
                    busy = true;
                    const controls = Array.from(document.querySelectorAll('input, textarea, select, button'));
                    const disabled = controls.map(control => control.disabled);
                    controls.forEach(control => control.disabled = true);
                    try {
                        const response = await fetch(form.action, {
                            method: 'POST', body: data,
                            headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}
                        });
                        const payload = await response.json();
                        if (!response.ok) {
                            throw new Error(payload.errors ? Object.values(payload.errors).flat().join(' ') : payload.message || 'Resep belum dapat disimpan.');
                        }
                        window.location.reload();
                    } catch (error) {
                        showError(error.message || 'Gagal menyimpan resep. Input tetap tersedia; periksa sebelum mencoba lagi.');
                        busy = false;
                        controls.forEach((control, index) => control.disabled = disabled[index]);
                    }
                }));
                [ordinary, document.getElementById('eresep-finalize-form')].forEach(form => {
                    form?.addEventListener('submit', event => {
                        const dirty = dirtyOthers(null, undefined);
                        if (dirty.length) {
                            event.preventDefault();
                            showError(`Simpan atau batalkan perubahan pada ${labels(dirty)} sebelum menyimpan atau memfinalisasi resep. Jika beberapa racikan berubah, gunakan “Batalkan Perubahan” pada racikan lain agar satu racikan dapat disimpan tanpa membuang edit lainnya.`);
                        }
                    });
                });
            })();
        </script>
    @endif
@endsection
