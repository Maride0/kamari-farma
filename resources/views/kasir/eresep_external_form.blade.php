<x-app-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-900">Resep Eksternal</h2>
            <p class="mt-1 text-sm text-slate-600">Resep dari dokter luar klinik (read-only transaksi).</p>
        </div>
    </x-slot>

    @php
        $isEdit = $mode === 'edit';
        $isFinal = $isEdit && $eresep?->isFinal();
    @endphp

    <div class="py-6">
        <div class="mx-auto max-w-5xl space-y-6">
            @if ($isEdit)
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="text-sm text-slate-600">ID Resep: <span class="font-semibold text-slate-900">{{ $eresep->id_eresep }}</span></div>
                    @if ($isFinal)
                        <span class="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">FINAL</span>
                    @else
                        <span class="inline-flex items-center rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">DRAFT</span>
                    @endif
                </div>
            @endif

            <form
                id="external-eresep-form"
                method="POST"
                action="{{ $isEdit ? route('kasir.eresep.external.update', $eresep) : route('kasir.eresep.external.store') }}"
                class="space-y-6"
            >
                @csrf
                @if ($isEdit)
                    @method('PUT')
                @endif

                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Pasien</p>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-900">Pilih Pasien</label>
                            <select
                                name="id_pasien"
                                id="pasien-select"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) disabled @endif
                            >
                                <option value="">-- Pilih pasien --</option>
                                @foreach ($pasiens as $pasien)
                                    <option
                                        value="{{ $pasien->id_pasien }}"
                                        data-nama="{{ $pasien->nama_pasien }}"
                                        data-rm="{{ $pasien->no_rm }}"
                                        data-telepon="{{ $pasien->no_telp }}"
                                        data-alamat="{{ $pasien->alamat }}"
                                        @selected(old('id_pasien', $eresep?->id_pasien) === $pasien->id_pasien)
                                    >
                                        {{ $pasien->nama_pasien ?? $pasien->id_pasien }}
                                    </option>
                                @endforeach
                            </select>
                            @error('id_pasien')
                                <p class="mt-2 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
                            <div class="grid gap-2">
                                <div>
                                    <p class="text-xs text-slate-500">No RM</p>
                                    <p id="pasien-no-rm" class="font-medium">{{ $eresep?->pasien?->no_rm ?? '-' }}</p>
                                </div>
                                <div>
                                    <p class="text-xs text-slate-500">Telepon</p>
                                    <p id="pasien-telepon" class="font-medium">{{ $eresep?->pasien?->no_telp ?? '-' }}</p>
                                </div>
                                <div>
                                    <p class="text-xs text-slate-500">Alamat</p>
                                    <p id="pasien-alamat" class="font-medium">{{ $eresep?->pasien?->alamat ?? '-' }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Dokter Eksternal</p>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-900">Nama Dokter</label>
                            <input
                                type="text"
                                name="external_doctor_name"
                                value="{{ old('external_doctor_name', $eresep?->external_doctor_name) }}"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) readonly @endif
                            />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-900">SIP</label>
                            <input
                                type="text"
                                name="external_doctor_sip"
                                value="{{ old('external_doctor_sip', $eresep?->external_doctor_sip) }}"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) readonly @endif
                            />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="text-sm font-semibold text-slate-900">Nama Klinik</label>
                            <input
                                type="text"
                                name="external_clinic_name"
                                value="{{ old('external_clinic_name', $eresep?->external_clinic_name) }}"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) readonly @endif
                            />
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-900">Tanggal Resep</label>
                            <input
                                type="date"
                                name="tgl_eresep"
                                value="{{ old('tgl_eresep', $eresep?->tgl_eresep?->format('Y-m-d')) }}"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) readonly @endif
                            />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-900">Diagnosis / Indikasi</label>
                            <input
                                type="text"
                                name="diagnosis_text"
                                value="{{ old('diagnosis_text', $eresep?->diagnosis_text) }}"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) readonly @endif
                            />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="text-sm font-semibold text-slate-900">Catatan Resep</label>
                            <textarea
                                name="catatan"
                                rows="2"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) readonly @endif
                            >{{ old('catatan', $eresep?->catatan) }}</textarea>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="text-sm font-semibold text-slate-900">Catatan Tambahan</label>
                            <textarea
                                name="notes"
                                rows="2"
                                class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                                @if ($isFinal) readonly @endif
                            >{{ old('notes', $eresep?->notes) }}</textarea>
                        </div>
                    </div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">Daftar Obat</h2>
                            <p class="mt-1 text-xs text-slate-500">Masukkan ID item yang valid.</p>
                        </div>
                        @if (! $isFinal)
                            <button
                                type="button"
                                id="add-row"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-sm hover:bg-slate-50"
                            >
                                + Tambah Obat
                            </button>
                        @endif
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Obat</th>
                                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Jumlah</th>
                                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Dosis</th>
                                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Aturan Pakai</th>
                                    <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Catatan</th>
                                    <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Aksi</th>
                                </tr>
                            </thead>
                            <tbody id="items-body" class="divide-y divide-slate-100 bg-white">
                                @php
                                    $items = $eresep?->items ?? collect();
                                @endphp
                                @forelse ($items as $index => $item)
                                    <tr>
                                        <td class="px-6 py-4">
                                            <input
                                                type="text"
                                                name="items[{{ $index }}][id_item]"
                                                value="{{ old("items.$index.id_item", $item->id_item) }}"
                                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                                @if ($isFinal) readonly @endif
                                            />
                                        </td>
                                        <td class="px-6 py-4">
                                            <input
                                                type="number"
                                                min="1"
                                                name="items[{{ $index }}][qty]"
                                                value="{{ old("items.$index.qty", $item->qty) }}"
                                                class="w-24 rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                                @if ($isFinal) readonly @endif
                                            />
                                        </td>
                                        <td class="px-6 py-4">
                                            <input
                                                type="text"
                                                name="items[{{ $index }}][dosis]"
                                                value="{{ old("items.$index.dosis", $item->dosis) }}"
                                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                                @if ($isFinal) readonly @endif
                                            />
                                        </td>
                                        <td class="px-6 py-4">
                                            <input
                                                type="text"
                                                name="items[{{ $index }}][aturan_pakai]"
                                                value="{{ old("items.$index.aturan_pakai", $item->aturan_pakai) }}"
                                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                                @if ($isFinal) readonly @endif
                                            />
                                        </td>
                                        <td class="px-6 py-4">
                                            <input
                                                type="text"
                                                name="items[{{ $index }}][catatan_item]"
                                                value="{{ old("items.$index.catatan_item", $item->catatan_item) }}"
                                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                                @if ($isFinal) readonly @endif
                                            />
                                        </td>
                                        <td class="px-6 py-4 text-right">
                                            @if (! $isFinal)
                                                <button type="button" class="remove-row text-xs font-semibold text-rose-600">Hapus</button>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td class="px-6 py-6 text-center text-sm text-slate-500" colspan="6">
                                            Belum ada item.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if (! $isFinal)
                    <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 pt-6">
                        <button
                            type="submit"
                            class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-5 py-2.5 text-sm font-semibold text-white"
                        >
                            Simpan Draft
                        </button>
                    </div>
                @endif
            </form>

            @if ($isEdit)
                <form
                    method="POST"
                    action="{{ route('kasir.eresep.external.finalize', $eresep) }}"
                    onsubmit="return confirm('Finalisasi resep eksternal?')"
                    class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"
                >
                    @csrf
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm font-semibold text-slate-900">Finalisasi Resep</p>
                            <p class="mt-1 text-xs text-slate-500">Setelah final, resep tidak dapat diubah.</p>
                        </div>
                        <button
                            type="submit"
                            class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-700"
                            @if ($isFinal) disabled @endif
                        >
                            Finalize
                        </button>
                    </div>
                </form>
            @endif
        </div>
    </div>

    <template id="row-template">
        <tr>
            <td class="px-6 py-4">
                <input type="text" name="__NAME__[id_item]" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
            </td>
            <td class="px-6 py-4">
                <input type="number" min="1" name="__NAME__[qty]" value="1" class="w-24 rounded-lg border border-slate-300 px-3 py-2 text-sm" />
            </td>
            <td class="px-6 py-4">
                <input type="text" name="__NAME__[dosis]" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
            </td>
            <td class="px-6 py-4">
                <input type="text" name="__NAME__[aturan_pakai]" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
            </td>
            <td class="px-6 py-4">
                <input type="text" name="__NAME__[catatan_item]" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
            </td>
            <td class="px-6 py-4 text-right">
                <button type="button" class="remove-row text-xs font-semibold text-rose-600">Hapus</button>
            </td>
        </tr>
    </template>

    <script>
        (function () {
            const pasienSelect = document.getElementById('pasien-select');
            const pasienNoRm = document.getElementById('pasien-no-rm');
            const pasienTelepon = document.getElementById('pasien-telepon');
            const pasienAlamat = document.getElementById('pasien-alamat');

            if (pasienSelect) {
                pasienSelect.addEventListener('change', () => {
                    const selected = pasienSelect.options[pasienSelect.selectedIndex];
                    pasienNoRm.textContent = selected?.dataset.rm || '-';
                    pasienTelepon.textContent = selected?.dataset.telepon || '-';
                    pasienAlamat.textContent = selected?.dataset.alamat || '-';
                });
            }

            const addButton = document.getElementById('add-row');
            const body = document.getElementById('items-body');
            const template = document.getElementById('row-template');
            let index = body ? body.querySelectorAll('input[name*="[id_item]"]').length : 0;

            const attachRemove = (row) => {
                const btn = row.querySelector('.remove-row');
                if (btn) {
                    btn.addEventListener('click', () => row.remove());
                }
            };

            if (body) {
                body.querySelectorAll('tr').forEach((row) => attachRemove(row));
            }

            if (addButton && body && template) {
                addButton.addEventListener('click', () => {
                    const clone = template.content.cloneNode(true);
                    const row = clone.querySelector('tr');
                    row.innerHTML = row.innerHTML.replaceAll('__NAME__', `items[${index}]`);
                    index += 1;
                    body.appendChild(row);
                    attachRemove(row);
                });
            }
        })();
    </script>
</x-app-layout>
