<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">Jadwal Praktik</h2>
                <p class="mt-1 text-sm text-slate-500">Ringkasan jam praktik mingguan semua dokter.</p>
            </div>
            <a href="{{ route('admin.schedules.create') }}" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800">+ Tambah Jadwal</a>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-7xl space-y-4">
            @if (session('success'))
                <p class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('success') }}</p>
            @endif
            <form method="GET" class="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="min-w-[240px] flex-1">
                    <label for="schedule-search" class="text-sm font-semibold text-slate-700">Cari dokter</label>
                    <input id="schedule-search" type="search" name="q" value="{{ $search }}" placeholder="ID, nama, atau email" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                </div>
                <button class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Cari</button>
                @if ($search !== '')
                    <a href="{{ route('admin.schedules.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700">Reset</a>
                @endif
            </form>

            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                <table class="min-w-[980px] w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-4 py-3">Dokter</th>
                            @foreach (\App\Services\DoctorScheduleService::DAYS as $label)
                                <th class="px-3 py-3">{{ $label }}</th>
                            @endforeach
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($dokters as $dokter)
                            <tr class="align-top text-slate-700">
                                <td class="px-4 py-4">
                                    <p class="font-semibold text-slate-900">{{ $dokter->user?->name ?? '-' }}</p>
                                    <p class="mt-1 font-mono text-xs text-slate-500">{{ $dokter->id_dokter }}</p>
                                </td>
                                @foreach (\App\Services\DoctorScheduleService::DAYS as $day => $label)
                                    <td class="px-3 py-4">
                                        @forelse ($dokter->practiceSchedules->where('weekday', $day) as $schedule)
                                            <div class="whitespace-nowrap text-xs font-medium text-slate-700">{{ $schedules->intervalLabel($schedule) }}</div>
                                        @empty
                                            <span class="text-xs text-slate-400">Tidak praktik</span>
                                        @endforelse
                                    </td>
                                @endforeach
                                <td class="px-4 py-4 text-right">
                                    <a href="{{ route('admin.dokter.schedules.index', $dokter) }}" class="rounded-md border border-slate-200 px-3 py-2 text-xs font-semibold text-teal-700 hover:bg-slate-50">Kelola</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-4 py-8 text-center text-sm text-slate-500">Belum ada dokter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-admin-layout>
