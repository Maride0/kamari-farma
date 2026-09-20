<x-admin-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Settings / Akuntansi</h2>
            <p class="text-xs text-slate-500">Pengaturan akun default berdasarkan kode COA.</p>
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
                    <input type="hidden" name="section" value="akuntansi" />

                    <div>
                        <h3 class="text-sm font-semibold text-slate-800">Default Akun Akuntansi</h3>
                        <p class="text-xs text-slate-500">Isi dengan kode akun (kode_akun) yang valid.</p>
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Kas</label>
                            <input type="text" name="coa_kas_code" value="{{ old('coa_kas_code', $coaKas) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Bank</label>
                            <input type="text" name="coa_bank_code" value="{{ old('coa_bank_code', $coaBank) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Dana QRIS dalam Settlement</label>
                            <input type="text" name="coa_qris_settlement_code" value="{{ old('coa_qris_settlement_code', $coaQrisSettlement) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Beban MDR QRIS</label>
                            <input type="text" name="coa_mdr_qris_code" value="{{ old('coa_mdr_qris_code', $coaMdrQris) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Penjualan Obat</label>
                            <input type="text" name="coa_penjualan_obat_code" value="{{ old('coa_penjualan_obat_code', $coaPenjualanObat) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">PPN Keluaran</label>
                            <input type="text" name="coa_ppn_keluaran_code" value="{{ old('coa_ppn_keluaran_code', $coaPpnKeluaran) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Pendapatan Jasa Konsultasi</label>
                            <input type="text" name="coa_pendapatan_jasa_dokter_code" value="{{ old('coa_pendapatan_jasa_dokter_code', $coaPendapatanJasaDokter) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Utang Jasa Dokter</label>
                            <input type="text" name="coa_utang_jasa_dokter_code" value="{{ old('coa_utang_jasa_dokter_code', $coaUtangJasaDokter) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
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
