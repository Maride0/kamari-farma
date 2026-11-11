<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-slate-800">Pendaftaran Pasien</h2>
            <div class="text-xs text-slate-500">Daftarkan pasien untuk kunjungan langsung atau reservasi.</div>
        </div>
    </x-slot>

    <div class="min-h-[calc(100vh-120px)] bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            @include('kasir.doctor-schedules')

            @php
                $doctorTodayHours = $onDuty->mapWithKeys(function ($row) {
                    return [$row['doctor']->id_dokter => collect($row['intervals'])->map(function ($interval) {
                        $label = $interval['start']->format('H:i').'–'.$interval['end']->format('H:i');
                        $label .= $interval['start']->isSameDay($interval['end']) ? '' : ' (+1 hari)';
                        if ($interval['capacity']['configured']) {
                            $label .= ' · Estimasi '.$interval['capacity']['used'].'/'.$interval['capacity']['capacity'].' pasien';
                            if ($interval['capacity']['exceeded']) { $label .= ' · Kapasitas estimasi sesi telah terlampaui.'; }
                        } else { $label .= ' · Kapasitas belum diatur'; }
                        return $label;
                    })->values()->all()];
                })->all();
                $initialMode = old('mode', session('registration_mode', session('reservation_success') ? 'reservation' : 'walk_in'));
                $sharedPatient = old('id_pasien', old('reservation_id_pasien'));
                $sharedDoctor = old('id_dokter', old('reservation_id_dokter'));
            @endphp
            <div id="patient-registration-card" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm" x-data="{ mode: @js($initialMode === 'reservation' ? 'reservation' : 'walk_in') }">
                <div class="mb-5 flex flex-wrap items-center gap-2" role="tablist" aria-label="Mode pendaftaran">
                    <button type="button" data-mode="walk_in" role="tab" :aria-selected="mode === 'walk_in'" @click="mode = 'walk_in'" :class="mode === 'walk_in' ? 'bg-teal-600 text-white' : 'bg-slate-100 text-slate-600'" class="rounded-lg px-4 py-2 text-sm font-semibold">Datang Langsung</button>
                    <button type="button" data-mode="reservation" role="tab" :aria-selected="mode === 'reservation'" @click="mode = 'reservation'" :class="mode === 'reservation' ? 'bg-teal-600 text-white' : 'bg-slate-100 text-slate-600'" class="rounded-lg px-4 py-2 text-sm font-semibold">Reservasi</button>
                </div>

                <div class="grid gap-4 lg:grid-cols-2">
                    <div class="lg:col-span-2" x-data="patientSelector" data-patients="{{ $pasiens->toJson() }}" @click.outside="close()">
                        <div class="flex items-center justify-between"><label for="registration-patient" :for="'registration-patient-search'" class="text-sm font-semibold text-slate-700">Pasien</label><a href="{{ route('kasir.pasien.create') }}" class="text-xs font-semibold text-teal-600 hover:text-teal-700">+ Pasien Baru</a></div>
                        <select id="registration-patient" x-ref="source" :hidden="true" :tabindex="-1" :aria-hidden="true" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                            <option value="">Pilih pasien</option>
                            @foreach ($pasiens as $pasien)<option value="{{ $pasien->id_pasien }}" @selected($sharedPatient === $pasien->id_pasien)>{{ $pasien->nama_pasien }} ({{ $pasien->no_rm ?? $pasien->id_pasien }})</option>@endforeach
                        </select>
                        <div class="relative mt-2" x-cloak>
                            <div class="flex gap-2">
                                <input id="registration-patient-search" x-ref="search" type="text" autocomplete="off"
                                    role="combobox" aria-autocomplete="list" aria-haspopup="listbox"
                                    :aria-expanded="open.toString()" :aria-controls="listId" :aria-activedescendant="activeId"
                                    aria-describedby="registration-patient-help" :value="query"
                                    @input="edit($event.target.value)" @focus="open = true" @click="open = true" @keydown="navigate($event)"
                                    placeholder="Cari nama pasien atau No. RM"
                                    class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-teal-500">
                                <button type="button" x-show="query || selectedId" @click="clear()" aria-label="Hapus pilihan pasien"
                                    class="rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-600 focus:outline-none focus:ring-2 focus:ring-teal-500">Bersihkan</button>
                            </div>
                            <div x-show="open" class="absolute z-30 mt-1 w-full rounded-lg border border-slate-200 bg-white shadow-lg">
                                <ul :id="listId" role="listbox" aria-label="Hasil pencarian pasien" class="max-h-56 overflow-y-auto py-1">
                                    <template x-for="(patient, index) in results" :key="patient.id">
                                        <li role="option" :id="`${listId}-${index}`" :data-patient-option="index"
                                            :aria-selected="(selectedId === patient.id).toString()" @mousedown.prevent @click="select(patient)"
                                            @mouseenter="active = index" :class="active === index ? 'bg-teal-50 ring-2 ring-inset ring-teal-500' : ''"
                                            class="cursor-pointer px-3 py-2 text-sm text-slate-700" x-text="patient.label"></li>
                                    </template>
                                </ul>
                                <p x-show="results.length === 0" role="status" class="px-3 py-3 text-sm text-slate-500">Pasien tidak ditemukan.</p>
                            </div>
                        </div>
                        <p id="registration-patient-help" class="mt-1 text-xs text-slate-500">Cari nama atau No. RM, lalu pilih pasien dari hasil pencarian.</p>
                        @error('id_pasien')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror @error('reservation_id_pasien')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                        @if ($pasiens->isEmpty())<p class="mt-2 text-xs text-amber-600">Belum ada pasien. Tambahkan pasien terlebih dahulu.</p>@endif
                    </div>
                    <div id="shared-doctor-field" :class="mode === 'reservation' ? 'lg:col-span-2' : ''">
                        <label for="registration-doctor" class="text-sm font-semibold text-slate-700">Dokter</label>
                        <select id="registration-doctor" name="id_dokter" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700" @disabled($onDuty->isEmpty())>
                            <option value="">Pilih dokter</option>
                            @foreach ($onDuty as $row)<option value="{{ $row['doctor']->id_dokter }}" @selected($sharedDoctor === $row['doctor']->id_dokter)>{{ $row['doctor']->user?->name ?? $row['doctor']->id_dokter }}</option>@endforeach
                        </select>
                        <p id="registration-doctor-hours" class="mt-2 text-xs text-slate-500" @if ($onDuty->isEmpty()) hidden @endif>Jam praktik hari ini: <span data-doctor-hours></span></p>
                        @error('id_dokter')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror @error('reservation_id_dokter')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>

                    <form method="POST" action="{{ route('kasir.pendaftaran.store') }}" class="contents" x-show="mode === 'walk_in'" x-cloak>
                        @csrf <input type="hidden" name="mode" value="walk_in"><input type="hidden" name="id_pasien" data-shared-patient><input type="hidden" name="id_dokter" data-shared-doctor>
                        <div id="walk-in-registration-time" class="mt-5 border-t border-slate-100 pt-5"><label class="text-sm font-semibold text-slate-700">Waktu Pendaftaran</label><p class="mt-2 text-sm text-slate-700">Dicatat otomatis saat disimpan.</p><p class="text-xs text-slate-500">Tanggal saat ini: {{ $at->format('d-m-Y') }}</p></div>
                        <div id="walk-in-complaint" class="lg:col-span-2"><label for="walk-in-keluhan" class="text-sm font-semibold text-slate-700">Keluhan Awal / Alasan Kunjungan (opsional)</label><textarea id="walk-in-keluhan" name="keluhan_awal" rows="3" maxlength="255" class="mt-2 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">{{ old('keluhan_awal') }}</textarea>@error('keluhan_awal')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                        <div class="lg:col-span-2 flex justify-end"><button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white" @disabled($pasiens->isEmpty() || $onDuty->isEmpty())>Simpan Pendaftaran</button></div>
                    </form>

                    <form method="POST" action="{{ route('kasir.pendaftaran.reservasi.store') }}" data-unified-reservation-form class="contents" x-show="mode === 'reservation'" x-cloak>
                        @csrf <input type="hidden" name="mode" value="reservation"><input type="hidden" name="id_pasien" data-shared-patient><input type="hidden" name="id_dokter" data-shared-doctor>
                        <div id="reservation-date-field"><label for="reservation-date" class="text-sm font-semibold text-slate-700">Tanggal Kunjungan</label><input id="reservation-date" type="date" name="service_date" min="{{ $today }}" value="{{ old('service_date', $today) }}" required class="mt-2 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">@error('service_date')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                        <div id="reservation-session-field"><label for="reservation-session" class="text-sm font-semibold text-slate-700">Jam Praktik</label><select id="reservation-session" name="doctor_practice_schedule_id" required disabled class="mt-2 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"><option value="">Pilih dokter dan tanggal terlebih dahulu</option></select>@error('doctor_practice_schedule_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror<p id="reservation-session-message" class="mt-1 text-xs text-slate-500"></p></div>
                        <div class="lg:col-span-2"><label for="reservation-keluhan-awal" class="text-sm font-semibold text-slate-700">Keluhan Awal / Alasan Kunjungan (opsional)</label><textarea id="reservation-keluhan-awal" name="keluhan_awal" rows="3" maxlength="255" class="mt-2 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">{{ old('keluhan_awal') }}</textarea>@error('keluhan_awal')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                        <div class="lg:col-span-2 flex justify-end"><button type="submit" id="reservation-submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white">Simpan Reservasi</button></div>
                    </form>
                </div>
            </div>

            <script>
                (() => {
                    const patient = document.getElementById('registration-patient');
                    const doctor = document.getElementById('registration-doctor');
                    const allDoctors = @json($dokters->map(fn ($doctor) => ['id' => $doctor->id_dokter, 'name' => $doctor->user?->name ?? $doctor->id_dokter])->values());
                    const onDutyDoctors = @json($onDuty->map(fn ($row) => ['id' => $row['doctor']->id_dokter, 'name' => $row['doctor']->user?->name ?? $row['doctor']->id_dokter])->values());
                    function setDoctorMode(mode) {
                        const source = mode === 'reservation' ? allDoctors : onDutyDoctors;
                        const selected = doctor.value;
                        doctor.innerHTML = '<option value="">Pilih dokter</option>';
                        source.forEach((item) => { const option = document.createElement('option'); option.value = item.id; option.textContent = item.name; option.selected = item.id === selected; doctor.appendChild(option); });
                        doctor.disabled = source.length === 0;
                        document.querySelectorAll('[data-shared-doctor]').forEach((input) => input.value = doctor.value);
                        renderHours();
                    }
                    document.querySelectorAll('[data-mode]').forEach((button) => button.addEventListener('click', () => setDoctorMode(button.dataset.mode)));
                    document.querySelectorAll('[data-shared-patient]').forEach((input) => input.value = patient?.value || '');
                    document.querySelectorAll('[data-shared-doctor]').forEach((input) => input.value = doctor?.value || '');
                    patient?.addEventListener('change', () => document.querySelectorAll('[data-shared-patient]').forEach((input) => input.value = patient.value));
                    doctor?.addEventListener('change', () => { document.querySelectorAll('[data-shared-doctor]').forEach((input) => input.value = doctor.value); renderHours(); loadSessions(); });
                    const hours = document.querySelector('[data-doctor-hours]'); const helper = document.getElementById('registration-doctor-hours'); const doctorHours = @json($doctorTodayHours);
                    function renderHours() { const labels = doctorHours[doctor?.value] || []; if (hours) hours.textContent = labels.join(', '); if (helper) helper.hidden = labels.length === 0; }
                    const date = document.getElementById('reservation-date'); const session = document.getElementById('reservation-session'); const submit = document.getElementById('reservation-submit'); const message = document.getElementById('reservation-session-message'); const endpoint = @json(route('kasir.pendaftaran.sessions'));
                    async function loadSessions() { session.innerHTML = '<option value="">Memuat sesi praktik...</option>'; session.disabled = true; submit.disabled = true; message.textContent = ''; if (!doctor?.value || !date?.value) { session.innerHTML = '<option value="">Pilih dokter dan tanggal terlebih dahulu</option>'; return; } try { const response = await fetch(endpoint + '?id_dokter=' + encodeURIComponent(doctor.value) + '&service_date=' + encodeURIComponent(date.value), {headers: {'Accept':'application/json'}}); if (!response.ok) throw new Error(); const payload = await response.json(); session.innerHTML = '<option value="">Pilih jam praktik</option>'; payload.data.forEach((item) => { const option = document.createElement('option'); option.value = item.schedule_id; option.textContent = item.label + (item.capacity.configured ? ' · Estimasi ' + item.capacity.used + '/' + item.capacity.capacity + ' pasien' : '') + (item.capacity.exceeded ? ' · ' + item.capacity.warning : ''); session.appendChild(option); }); session.disabled = payload.data.length === 0; submit.disabled = payload.data.length === 0; message.textContent = payload.message || (!payload.data.length ? 'Tidak ada sesi praktik yang tersedia pada tanggal tersebut.' : ''); } catch (e) { session.innerHTML = '<option value="">Sesi tidak tersedia</option>'; message.textContent = 'Sesi praktik tidak dapat dimuat.'; } }
                    date?.addEventListener('change', loadSessions); setDoctorMode(@js($initialMode === 'reservation' ? 'reservation' : 'walk_in')); loadSessions();
                })();
            </script>

            @php
                $queueNumbers = \App\View\QueueNumber::forRegistrations(collect(), session('reservation_success.id_registrasi'));
            @endphp

            @if (session('reservation_success'))
                @php
                    $reservationSuccess = session('reservation_success');
                @endphp
                <div class="rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-teal-800">
                    <p class="font-semibold">Reservasi berhasil.</p>
                    <p class="mt-1">ID Reservasi: <span class="font-mono">{{ $reservationSuccess['id_registrasi'] }}</span> · Nomor Antrean: <strong>{{ $queueNumbers->formatId($reservationSuccess['id_registrasi'], $reservationSuccess['queue_number']) }}</strong></p>
                    <p>{{ $reservationSuccess['doctor'] }} · {{ $reservationSuccess['service_date'] }} · {{ $reservationSuccess['session'] }}</p>
                </div>
            @endif

            <script>
                (() => {
                    const select = document.getElementById('registration-doctor');
                    const helper = document.getElementById('registration-doctor-hours');
                    const hours = helper?.querySelector('[data-doctor-hours]');
                    const doctorHours = @json($doctorTodayHours);
                    if (!select || !helper || !hours) return;
                    const render = () => {
                        const labels = doctorHours[select.value] || [];
                        hours.textContent = labels.join(', ');
                        helper.hidden = labels.length === 0;
                    };
                    select.addEventListener('change', render);
                    render();
                })();
            </script>

        </div>
    </div>
</x-app-layout>
