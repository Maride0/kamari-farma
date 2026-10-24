<x-admin-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Settings / QRIS</h2>
            <p class="text-xs text-slate-500">Pengaturan biaya QRIS.</p>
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
                <div class="mb-4">
                    <div>
                        <h3 class="text-sm font-semibold text-slate-800">MDR QRIS</h3>
                        <p class="text-xs text-slate-500">Pengaturan biaya MDR QRIS.</p>
                    </div>
                </div>
                <form method="POST" action="{{ route('admin.settings.update') }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="section" value="qris" />
                    <div>
                    <label class="text-sm font-semibold text-slate-700">MDR QRIS (%)</label>
                    <input
                        type="number"
                        name="qris_mdr_percent"
                        min="0"
                        max="100"
                        step="0.001"
                        value="{{ old('qris_mdr_percent', rtrim(rtrim(number_format($qrisMdrPercent * 100, 3, '.', ''), '0'), '.')) }}"
                        class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700"
                    />
                    <p class="mt-1 text-xs text-slate-500">Masukkan persentase MDR, misalnya 0.7 untuk 0,7%. Nilai disimpan sebagai rasio.</p>
                    </div>
                    <div>
                        <label for="qris_mdr_free_threshold" class="text-sm font-semibold text-slate-700">Batas transaksi bebas MDR</label>
                        <input id="qris_mdr_free_threshold" type="number" name="qris_mdr_free_threshold" min="0" max="2147483647" step="1" required value="{{ old('qris_mdr_free_threshold', $qrisMdrFreeThreshold) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700" />
                        <p class="mt-1 text-xs text-slate-500">Batas tersimpan: Rp{{ number_format($qrisMdrFreeThreshold, 0, ',', '.') }}. Pembayaran setelah diskon sampai batas ini bebas MDR. Di atas batas, MDR dihitung dari seluruh pembayaran.</p>
                        @error('qris_mdr_free_threshold') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        @error('qris_mdr_percent') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Simpan Pengaturan</button>
                </form>
            </div>
        </div>
    </div>
</x-admin-layout>
