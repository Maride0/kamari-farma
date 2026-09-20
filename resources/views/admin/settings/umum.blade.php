<x-admin-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Settings / Umum</h2>
            <p class="text-xs text-slate-500">Identitas apotek.</p>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-5xl space-y-6">
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ route('admin.settings.umum') }}" class="rounded-full px-4 py-2 text-sm font-semibold {{ request()->routeIs('admin.settings.umum') ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 border border-slate-200' }}">Umum</a>
                <a href="{{ route('admin.settings.akuntansi') }}" class="rounded-full px-4 py-2 text-sm font-semibold {{ request()->routeIs('admin.settings.akuntansi') ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 border border-slate-200' }}">Akuntansi</a>
                <a href="{{ route('admin.settings.fee-dokter') }}" class="rounded-full px-4 py-2 text-sm font-semibold {{ request()->routeIs('admin.settings.fee-dokter') ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 border border-slate-200' }}">Fee Dokter</a>
                <a href="{{ route('admin.settings.qris') }}" class="rounded-full px-4 py-2 text-sm font-semibold {{ request()->routeIs('admin.settings.qris') ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 border border-slate-200' }}">QRIS / Fees</a>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <form method="POST" action="{{ route('admin.settings.update') }}" class="space-y-6">
                    @csrf
                    <input type="hidden" name="section" value="umum" />

                    <div>
                        <h3 class="text-sm font-semibold text-slate-800">IDENTITAS APOTEK</h3>
                        <p class="text-xs text-slate-500">Digunakan untuk header dokumen dan laporan.</p>
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="md:col-span-2">
                            <label class="text-sm font-semibold text-slate-700">Nama Apotek</label>
                            <input type="text" name="apotek_name" value="{{ old('apotek_name', $apotekName) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">SIA</label>
                            <input type="text" name="apotek_sia" value="{{ old('apotek_sia', $apotekSia) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Telepon</label>
                            <input type="text" name="apotek_phone" value="{{ old('apotek_phone', $apotekPhone) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div class="md:col-span-2">
                            <label class="text-sm font-semibold text-slate-700">Alamat</label>
                            <textarea name="apotek_address" rows="3" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none">{{ old('apotek_address', $apotekAddress) }}</textarea>
                        </div>
                        <div class="md:col-span-2">
                            <label class="text-sm font-semibold text-slate-700">Jam Operasional</label>
                            <input type="text" name="apotek_operational_hours" value="{{ old('apotek_operational_hours', $apotekOperationalHours) }}" placeholder="Setiap Hari, 07.30 - 21.30 WIB" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                    </div>

                    <div class="border-t border-slate-100 pt-5">
                        <h3 class="text-sm font-semibold text-slate-800">APOTEKER PENANGGUNG JAWAB</h3>
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="md:col-span-2">
                            <label class="text-sm font-semibold text-slate-700">Nama APA</label>
                            <input type="text" name="apoteker_penanggung_jawab_name" value="{{ old('apoteker_penanggung_jawab_name', $apotekerName) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">SIPA</label>
                            <input type="text" name="apoteker_sipa" value="{{ old('apoteker_sipa', $apotekerSipa) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">STRA</label>
                            <input type="text" name="apoteker_stra" value="{{ old('apoteker_stra', $apotekerStra) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <button type="submit" class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800">Simpan Pengaturan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-admin-layout>
