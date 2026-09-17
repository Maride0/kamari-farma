<x-admin-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-slate-800">Jadwal Praktik — {{ $dokter->user?->name ?? $dokter->id_dokter }}</h2>
    </x-slot>
    <div class="bg-slate-50 px-4 py-6 sm:px-6">
        <div class="mx-auto max-w-3xl space-y-4">
            <a href="{{ route('admin.dokter.edit', $dokter) }}" class="text-sm text-teal-700">Kembali ke data dokter</a>
            @if (session('success'))
                <p class="rounded-lg bg-emerald-50 p-3 text-emerald-800">{{ session('success') }}</p>
            @endif
            @if ($errors->any())
                <ul class="rounded-lg bg-rose-50 p-3 text-rose-700" role="alert">
                    @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            @endif
            <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600">
                <p>Zona waktu: {{ config('app.timezone') }}. Jadwal berulang setiap minggu. Satu interval dapat melayani banyak pasien.</p>
                <p>Jam selesai yang lebih awal dari jam mulai berarti selesai hari berikutnya. Jam mulai termasuk waktu praktik; tepat jam selesai, praktik berakhir.</p>
                <p class="mt-2">Catatan jadwal lama (referensi saja): {{ $dokter->jadwal_praktek ?: 'Tidak ada' }}. Catatan ini tidak menentukan ketersediaan dokter.</p>
            </div>
            @foreach (\App\Services\DoctorScheduleService::DAYS as $day => $label)
                <section class="rounded-xl border border-slate-200 bg-white p-5">
                    <h3 class="font-semibold text-slate-800">{{ $label }}</h3>
                    @forelse ($dokter->practiceSchedules->where('weekday', $day) as $schedule)
                        <div class="mt-3 border-t border-slate-100 pt-3">
                            <p class="mb-2 text-sm text-slate-600">{{ $schedules->intervalLabel($schedule) }}</p>
                            <form method="POST" action="{{ route('admin.dokter.schedules.update', [$dokter, $schedule->id]) }}" class="flex flex-wrap items-end gap-3">
                                @csrf @method('PUT')
                                <input type="hidden" name="editing_schedule" value="{{ $schedule->id }}">
                                @include('admin.dokter.schedule-fields', ['editing' => (string) old('editing_schedule') === (string) $schedule->id])
                                <button class="rounded-lg bg-slate-900 px-3 py-2 text-sm text-white">Simpan Interval</button>
                            </form>
                            <form method="POST" action="{{ route('admin.dokter.schedules.destroy', [$dokter, $schedule->id]) }}" class="mt-2" onsubmit="return confirm('Hapus interval praktik ini?')">
                                @csrf @method('DELETE')
                                <button class="text-sm text-rose-700">Hapus Interval</button>
                            </form>
                        </div>
                    @empty
                        <p class="mt-2 text-sm text-slate-500">Tidak Praktik</p>
                    @endforelse
                </section>
            @endforeach
            <section class="rounded-xl border border-slate-200 bg-white p-5">
                <h3 class="mb-3 font-semibold text-slate-800">Tambah Interval</h3>
                <form method="POST" action="{{ route('admin.dokter.schedules.store', $dokter) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    @include('admin.dokter.schedule-fields', ['schedule' => null, 'editing' => ! old('editing_schedule')])
                    <button class="rounded-lg bg-teal-600 px-3 py-2 text-sm text-white">Tambah Interval</button>
                </form>
            </section>
        </div>
    </div>
</x-admin-layout>
