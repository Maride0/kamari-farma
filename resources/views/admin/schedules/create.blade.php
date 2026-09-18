<x-admin-layout>
    @php
        $existingSchedules = $dokters->mapWithKeys(function ($dokter) use ($schedules) {
            return [
                $dokter->id_dokter => $dokter->practiceSchedules
                    ->groupBy('weekday')
                    ->map(fn ($rows) => $rows->map(fn ($row) => [
                        'label' => $schedules->intervalLabel($row),
                    ])->values()->all())
                    ->all(),
            ];
        })->all();
        $manageScheduleUrl = route('admin.dokter.schedules.index', ['dokter' => '__DOCTOR__']);
    @endphp
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Tambah Jadwal</h2>
            <p class="mt-1 text-sm text-slate-500">Tambahkan jam praktik mingguan untuk satu dokter.</p>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6">
        <div class="mx-auto max-w-4xl" x-data="scheduleRows()">
            @if ($errors->any())
                <ul class="mb-4 rounded-lg bg-rose-50 p-3 text-sm text-rose-700" role="alert">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
            <form method="POST" action="{{ route('admin.schedules.store') }}" class="space-y-4">
                @csrf
                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <label for="doctor" class="text-sm font-semibold text-slate-700">Dokter</label>
                    <div class="mt-2 flex flex-wrap items-center gap-3">
                        <select id="doctor" name="id_dokter" required class="min-w-[280px] flex-1 rounded-lg border-slate-300 text-sm">
                        <option value="">Pilih dokter</option>
                        @foreach ($dokters as $dokter)
                            <option value="{{ $dokter->id_dokter }}" @selected(old('id_dokter', request('dokter')) === $dokter->id_dokter)>{{ $dokter->user?->name ?? $dokter->id_dokter }} ({{ $dokter->id_dokter }})</option>
                        @endforeach
                        </select>
                        <a id="manage-doctor-schedule" href="#" class="hidden text-sm font-semibold text-teal-700 hover:text-teal-900">Kelola Jadwal</a>
                    </div>
                </div>

                <div class="space-y-3">
                    @foreach (\App\Services\DoctorScheduleService::DAYS as $day => $label)
                        @php
                            $oldRows = old("schedules.$day", []);
                            $rows = is_array($oldRows) && $oldRows !== [] ? $oldRows : [['start_time' => '', 'end_time' => '']];
                            $active = old("schedules.$day") !== null ? $oldRows !== [] : request('weekday') == $day;
                            $selectedDoctorId = old('id_dokter', request('dokter'));
                            $initialIntervals = $selectedDoctorId && isset($existingSchedules[$selectedDoctorId][$day])
                                ? $existingSchedules[$selectedDoctorId][$day]
                                : [];
                        @endphp
                        <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm" data-day-section="{{ $day }}">
                            <div class="flex items-center justify-between gap-3">
                                <label class="flex items-center gap-2 text-sm font-semibold text-slate-800">
                                    <input type="checkbox" class="rounded border-slate-300 text-teal-600" data-day-toggle @checked($active)>
                                    <span>{{ $label }}</span>
                                </label>
                                <button type="button" class="text-xs font-semibold text-teal-700 hover:text-teal-900" data-add-interval>+ Tambah jam</button>
                            </div>
                            <div class="mt-3 rounded-lg bg-slate-50 px-3 py-2" data-existing-schedules="{{ $day }}">
                                <p class="text-xs font-semibold text-slate-600">Jadwal saat ini</p>
                                <div class="mt-1 space-y-1 text-sm text-slate-700" data-existing-list>
                                    @forelse ($initialIntervals as $interval)
                                        <p class="text-sm font-medium text-slate-700">{{ $interval['label'] }}</p>
                                    @empty
                                        <p class="text-xs text-slate-400">Belum ada jadwal</p>
                                    @endforelse
                                </div>
                            </div>
                            <p class="mt-3 text-xs font-semibold text-slate-600">Tambah jam baru</p>
                            <div class="mt-3 space-y-2" data-intervals>
                                @foreach ($rows as $index => $row)
                                    <div class="flex flex-wrap items-end gap-3" data-interval-row>
                                        <label class="text-xs font-semibold text-slate-600">Mulai
                                            <input type="time" name="schedules[{{ $day }}][{{ $index }}][start_time]" value="{{ $row['start_time'] ?? '' }}" step="60" class="mt-1 block rounded-md border-slate-300 text-sm" @disabled(!$active)>
                                        </label>
                                        <span class="pb-2 text-sm text-slate-400">–</span>
                                        <label class="text-xs font-semibold text-slate-600">Selesai
                                            <input type="time" name="schedules[{{ $day }}][{{ $index }}][end_time]" value="{{ $row['end_time'] ?? '' }}" step="60" class="mt-1 block rounded-md border-slate-300 text-sm" @disabled(!$active)>
                                        </label>
                                        <button type="button" class="pb-2 text-xs font-semibold text-rose-700 hover:text-rose-900" data-remove-interval>Hapus</button>
                                    </div>
                                @endforeach
                            </div>
                            <template data-interval-template>
                                <div class="flex flex-wrap items-end gap-3" data-interval-row>
                                    <label class="text-xs font-semibold text-slate-600">Mulai
                                        <input type="time" data-start step="60" class="mt-1 block rounded-md border-slate-300 text-sm">
                                    </label>
                                    <span class="pb-2 text-sm text-slate-400">–</span>
                                    <label class="text-xs font-semibold text-slate-600">Selesai
                                        <input type="time" data-end step="60" class="mt-1 block rounded-md border-slate-300 text-sm">
                                    </label>
                                    <button type="button" class="pb-2 text-xs font-semibold text-rose-700 hover:text-rose-900" data-remove-interval>Hapus</button>
                                </div>
                            </template>
                        </section>
                    @endforeach
                </div>

                <div class="flex items-center justify-end gap-2">
                    <a href="{{ route('admin.schedules.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Batal</a>
                    <button class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700">Simpan Jadwal</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function scheduleRows() {
            return {
                existingSchedules: @json($existingSchedules),
                manageScheduleUrl: @json($manageScheduleUrl),
                init() {
                    const doctor = this.$root.querySelector('#doctor');
                    const manageLink = this.$root.querySelector('#manage-doctor-schedule');
                    const renderExisting = () => {
                        const doctorSchedules = this.existingSchedules[doctor.value] || {};
                        this.$root.querySelectorAll('[data-existing-schedules]').forEach((container) => {
                            const intervals = doctorSchedules[container.dataset.existingSchedules] || [];
                            const list = container.querySelector('[data-existing-list]');
                            list.replaceChildren();
                            if (intervals.length === 0) {
                                const empty = document.createElement('p');
                                empty.className = 'text-xs text-slate-400';
                                empty.textContent = 'Belum ada jadwal';
                                list.appendChild(empty);
                                return;
                            }
                            intervals.forEach((interval) => {
                                const item = document.createElement('p');
                                item.className = 'text-sm font-medium text-slate-700';
                                item.textContent = interval.label;
                                list.appendChild(item);
                            });
                        });
                        if (doctor.value) {
                            manageLink.href = this.manageScheduleUrl.replace('__DOCTOR__', encodeURIComponent(doctor.value));
                            manageLink.classList.remove('hidden');
                        } else {
                            manageLink.href = '#';
                            manageLink.classList.add('hidden');
                        }
                    };
                    doctor.addEventListener('change', renderExisting);
                    this.$root.querySelectorAll('[data-day-section]').forEach((section) => {
                        const toggle = section.querySelector('[data-day-toggle]');
                        const sync = () => section.querySelectorAll('[data-interval-row] input').forEach((input) => input.disabled = !toggle.checked);
                        toggle.addEventListener('change', sync);
                        section.querySelector('[data-add-interval]').addEventListener('click', () => {
                            const day = section.dataset.daySection;
                            const intervals = section.querySelector('[data-intervals]');
                            const index = intervals.querySelectorAll('[data-interval-row]').length;
                            const row = section.querySelector('[data-interval-template]').content.cloneNode(true);
                            row.querySelector('[data-start]').name = `schedules[${day}][${index}][start_time]`;
                            row.querySelector('[data-end]').name = `schedules[${day}][${index}][end_time]`;
                            intervals.appendChild(row);
                            const added = intervals.lastElementChild;
                            added.querySelectorAll('input').forEach((input) => input.disabled = !toggle.checked);
                            added.querySelector('[data-remove-interval]').addEventListener('click', () => added.remove());
                        });
                        section.querySelectorAll('[data-remove-interval]').forEach((button) => button.addEventListener('click', () => button.closest('[data-interval-row]').remove()));
                        sync();
                    });
                    renderExisting();
                },
            };
        }
    </script>
</x-admin-layout>
