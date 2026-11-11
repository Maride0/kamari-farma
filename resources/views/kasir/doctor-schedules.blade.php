<section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="today-schedules">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 id="today-schedules" class="font-semibold text-slate-800">Jadwal Dokter Hari Ini</h3>
            <p class="text-xs text-slate-500">{{ $at->format('d-m-Y H:i') }} · {{ config('app.timezone') }}. Status diperiksa ulang saat pendaftaran disimpan.</p>
        </div>
        <button type="button" x-data="" x-on:click="$dispatch('open-modal', 'weekly-doctor-schedules')" class="text-sm font-semibold text-teal-700">Lihat Jadwal Lengkap</button>
    </div>
    <div class="mt-4 overflow-x-auto">
        <table class="min-w-full text-left text-sm">
            <thead><tr><th scope="col" class="p-2">Dokter</th><th scope="col" class="p-2">Jadwal Hari Ini</th></tr></thead>
            <tbody>
                @foreach ($scheduleRows as $row)
                    <tr class="border-t border-slate-100" data-doctor-id="{{ $row['doctor']->id_dokter }}">
                        <td class="p-2 align-top font-medium text-slate-800">{{ $row['doctor']->user?->name ?? $row['doctor']->id_dokter }}</td>
                        <td class="p-2 align-top">
                            <div class="space-y-3">
                                @forelse ($row['intervals'] as $interval)
                                    @php
                                        $intervalLabel = $interval['start']->format('H:i').'–'.$interval['end']->format('H:i');
                                        if (! $interval['start']->isSameDay($interval['end'])) {
                                            $intervalLabel .= ' (+1 hari)';
                                        }
                                    @endphp
                                    <div data-schedule-id="{{ $interval['schedule_id'] }}">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-semibold text-slate-800">{{ $intervalLabel }}</span>
                                            <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">{{ $interval['status'] }}</span>
                                        </div>
                                        @if ($interval['conflict'])
                                            <p class="mt-1 text-xs text-rose-600" role="alert">{{ \App\Services\DoctorScheduleService::CONFLICT_MESSAGE }}</p>
                                        @endif
                                        @if ($interval['schedule_id'] === null)
                                            <div class="mt-1 text-xs text-amber-600">Sesi ini hanya untuk pendaftaran yang sudah tersimpan.</div>
                                        @elseif ($interval['capacity']['configured'])
                                            <div class="mt-1 text-xs text-slate-500">Estimasi kapasitas · {{ $interval['capacity']['used'] }}/{{ $interval['capacity']['capacity'] }} pasien</div>
                                            @if ($interval['capacity']['exceeded'])
                                                <p class="text-xs text-amber-700" role="status">{{ $interval['capacity']['warning'] }}</p>
                                            @endif
                                        @else
                                            <div class="mt-1 text-xs text-amber-600">Estimasi kapasitas belum diatur</div>
                                        @endif
                                    </div>
                                @empty
                                    <p class="text-slate-500">Tidak praktik hari ini</p>
                                @endforelse
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($onDuty->isEmpty())
        <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-800" role="status">Tidak ada dokter yang sedang praktik. Pendaftaran belum dapat disimpan.</p>
    @endif
</section>
<x-modal name="weekly-doctor-schedules" focusable>
    <div class="max-h-[80vh] overflow-y-auto p-6">
        <h3 class="text-lg font-semibold">Jadwal Lengkap Dokter</h3>
        <p class="text-sm text-slate-500">{{ config('app.timezone') }} · Jadwal mingguan dikelola oleh admin. Untuk tanggal yang sudah memiliki pendaftaran, lihat sesi pada Jadwal Dokter Hari Ini.</p>
        @forelse ($dokters as $doctor)
            <section class="mt-4 border-t border-slate-200 pt-3">
                <h4 class="font-semibold">{{ $doctor->user?->name ?? $doctor->id_dokter }}{{ $schedules->isActive($doctor) ? '' : ' (Tidak aktif)' }}</h4>
                @foreach (\App\Services\DoctorScheduleService::DAYS as $day => $label)
                    <p class="mt-1 text-sm"><span class="font-medium">{{ $label }}:</span>
                        {{ $doctor->practiceSchedules->where('weekday', $day)->map(fn ($schedule) => $schedules->intervalLabel($schedule))->implode(', ') ?: 'Tidak Praktik' }}
                    </p>
                @endforeach
            </section>
        @empty
            <p class="mt-3 text-sm">Belum ada dokter.</p>
        @endforelse
        <button type="button" x-on:click="$dispatch('close')" class="mt-4 rounded-lg border border-slate-200 px-4 py-2 text-sm">Tutup</button>
    </div>
</x-modal>
