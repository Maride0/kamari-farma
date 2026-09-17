<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-slate-800">Edit Pasien</h2>
            <a
                href="{{ route('kasir.pasien.index') }}"
                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
            >
                Kembali
            </a>
        </div>
    </x-slot>

    <div class="min-h-[calc(100vh-120px)] bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-4xl space-y-6">
            @if ($errors->any())
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                    Periksa kembali input yang bertanda merah.
                </div>
            @endif

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="POST" action="{{ route('kasir.pasien.update', $pasien) }}" class="grid gap-4 lg:grid-cols-2">
                    @csrf
                    @method('PUT')
                    <div>
                        <label class="text-sm font-semibold text-slate-700">ID Pasien</label>
                        <input
                            type="text"
                            value="{{ $pasien->id_pasien }}"
                            disabled
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-600"
                        />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">No RM</label>
                        <input
                            type="text"
                            value="{{ $pasien->no_rm }}"
                            disabled
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-600"
                        />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Nama Pasien</label>
                        <input
                            type="text"
                            name="nama_pasien"
                            value="{{ old('nama_pasien', $pasien->nama_pasien) }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                        @error('nama_pasien')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">NIK (opsional)</label>
                        <input
                            type="text"
                            name="nik"
                            inputmode="numeric"
                            maxlength="16"
                            value="{{ old('nik', $pasien->nik) }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                        @error('nik')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Tanggal Lahir</label>
                        <input
                            type="date"
                            name="tgl_lahir"
                            value="{{ old('tgl_lahir', optional($pasien->tgl_lahir)->format('Y-m-d')) }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                        @error('tgl_lahir')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Jenis Kelamin</label>
                        <select
                            name="jenis_kelamin"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Pilih</option>
                            <option value="L" @selected(old('jenis_kelamin', $pasien->jenis_kelamin) === 'L')>Laki-laki</option>
                            <option value="P" @selected(old('jenis_kelamin', $pasien->jenis_kelamin) === 'P')>Perempuan</option>
                        </select>
                        @error('jenis_kelamin')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700">No Telp (opsional)</label>
                        <input
                            type="text"
                            name="no_telp"
                            value="{{ old('no_telp', $pasien->no_telp) }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                        @error('no_telp')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="lg:col-span-2">
                        <label class="text-sm font-semibold text-slate-700">Alamat (opsional)</label>
                        <textarea
                            name="alamat"
                            rows="3"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >{{ old('alamat', $pasien->alamat) }}</textarea>
                        @error('alamat')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="lg:col-span-2">
                        <label class="text-sm font-semibold text-slate-700">Alergi (opsional)</label>
                        <textarea name="alergi" rows="2" maxlength="2000" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none">{{ old('alergi', $pasien->alergi) }}</textarea>
                        @error('alergi') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="lg:col-span-2 flex items-center justify-end">
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-700"
                        >
                            Simpan Perubahan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
