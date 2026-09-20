<x-admin-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Settings / Fee Dokter</h2>
            <p class="text-xs text-slate-500">Pengaturan global untuk pembayaran konsultasi berikutnya.</p>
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
                    <input type="hidden" name="section" value="fee-dokter" />
                    <div>
                        <label class="text-sm font-semibold text-slate-700">Persentase Honor Dokter (%)</label>
                        <input type="number" name="doctor_fee_percent" min="0" max="100" step="1" value="{{ old('doctor_fee_percent', $doctorFeePercent) }}" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none" />
                        <p class="mt-1 text-xs text-slate-500">Persentase jasa konsultasi yang menjadi hak dokter pada pembayaran yang berhasil.</p>
                    </div>
                    <button type="submit" class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Simpan Pengaturan</button>
                </form>
            </div>
        </div>
    </div>
</x-admin-layout>
