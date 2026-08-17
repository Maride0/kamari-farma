<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-xl font-semibold text-slate-900">
                {{ $satuan->exists ? 'Edit Satuan' : 'Tambah Satuan' }}
            </h2>
            <a
                href="{{ route('admin.satuan.index') }}"
                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
            >
                Kembali
            </a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-3xl space-y-6 px-4 sm:px-6 lg:px-8">
            @if ($errors->any())
                <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    Periksa kembali input yang bertanda merah.
                </div>
            @endif

            <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <form
                    method="POST"
                    action="{{ $satuan->exists ? route('admin.satuan.update', $satuan) : route('admin.satuan.store') }}"
                    class="space-y-6"
                >
                    @csrf
                    @if ($satuan->exists)
                        @method('PUT')
                    @endif

                    <div>
                        <label class="text-sm font-semibold text-slate-700">Kode</label>
                        <input
                            type="text"
                            name="kode"
                            value="{{ old('kode', $satuan->kode) }}"
                            placeholder="contoh: tablet"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none @error('kode') border-red-300 @enderror"
                        />
                        @error('kode')
                            <div class="mt-1 text-xs text-red-600">{{ $message }}</div>
                        @enderror
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700">Nama</label>
                        <input
                            type="text"
                            name="nama"
                            value="{{ old('nama', $satuan->nama) }}"
                            placeholder="Nama satuan"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none @error('nama') border-red-300 @enderror"
                        />
                        @error('nama')
                            <div class="mt-1 text-xs text-red-600">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="flex items-center justify-end gap-2">
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
                        >
                            {{ $satuan->exists ? 'Simpan Perubahan' : 'Simpan Satuan' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-admin-layout>
