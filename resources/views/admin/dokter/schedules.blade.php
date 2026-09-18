<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Kelola Jadwal Praktik</h2>
                <p class="mt-1 text-sm text-slate-500">{{ $dokter->user?->name ?? $dokter->id_dokter }} · {{ $dokter->id_dokter }}</p>
            </div>
            <a href="{{ route('admin.schedules.index') }}" class="text-sm font-semibold text-teal-700 hover:text-teal-900">Kembali ke Jadwal Praktik</a>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6">
        <div class="mx-auto max-w-4xl space-y-4">
            @if (session('success'))
                <p class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('success') }}</p>
            @endif
            @if ($errors->any())
                <ul class="rounded-lg bg-rose-50 p-3 text-sm text-rose-700" role="alert">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            <div class="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">
                <p>Jadwal berulang setiap minggu. Dokter dapat memiliki lebih dari satu jam praktik dalam satu hari.</p>
            </div>

            <div class="space-y-3">
                @foreach (\App\Services\DoctorScheduleService::DAYS as $day => $label)
                    <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        <div class="mb-3 flex items-center justify-between gap-3">
                            <h3 class="font-semibold text-slate-800">{{ $label }}</h3>
                            <span class="text-xs text-slate-500">{{ $dokter->practiceSchedules->where('weekday', $day)->count() }} interval</span>
                        </div>
                        <div class="space-y-3">
                            @forelse ($dokter->practiceSchedules->where('weekday', $day) as $schedule)
                                <div class="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                    <form method="POST" action="{{ route('admin.dokter.schedules.update', [$dokter, $schedule->id]) }}" class="flex flex-wrap items-end gap-3">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="editing_schedule" value="{{ $schedule->id }}">
                                        <input type="hidden" name="weekday" value="{{ $schedule->weekday }}">
                                        <label class="text-xs font-semibold text-slate-600">Mulai
                                            <input type="time" name="start_time" required step="60" value="{{ (string) old('editing_schedule') === (string) $schedule->id ? old('start_time', substr($schedule->start_time, 0, 5)) : substr($schedule->start_time, 0, 5) }}" class="mt-1 block rounded-md border-slate-300 text-sm">
                                        </label>
                                        <label class="text-xs font-semibold text-slate-600">Selesai
                                            <input type="time" name="end_time" required step="60" value="{{ (string) old('editing_schedule') === (string) $schedule->id ? old('end_time', substr($schedule->end_time, 0, 5)) : substr($schedule->end_time, 0, 5) }}" class="mt-1 block rounded-md border-slate-300 text-sm">
                                        </label>
                                        <span class="pb-2 text-sm text-slate-500">{{ $schedules->intervalLabel($schedule) }}</span>
                                        <button class="rounded-md bg-slate-900 px-3 py-2 text-xs font-semibold text-white">Simpan</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.dokter.schedules.destroy', [$dokter, $schedule->id]) }}" class="mt-2" onsubmit="return confirm('Hapus interval praktik ini?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="text-xs font-semibold text-rose-700 hover:text-rose-900">Hapus interval</button>
                                    </form>
                                </div>
                            @empty
                                <p class="text-sm text-slate-500">Tidak praktik.</p>
                            @endforelse
                        </div>
                        <a href="{{ route('admin.schedules.create', ['dokter' => $dokter->id_dokter, 'weekday' => $day]) }}" class="mt-3 inline-flex text-xs font-semibold text-teal-700 hover:text-teal-900">+ Tambah jam</a>
                    </section>
                @endforeach
            </div>
        </div>
    </div>
</x-admin-layout>
