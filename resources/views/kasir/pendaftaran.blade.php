<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-slate-800">Pendaftaran Pasien</h2>
            <div class="text-xs text-slate-500">Daftarkan pasien untuk kunjungan langsung atau reservasi.</div>
        </div>
    </x-slot>

    <div class="min-h-[calc(100vh-120px)] bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            @if (session('success'))
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                    {{ session('success') }}
                </div>
            @endif

            @if ($errors->any())
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                    Periksa kembali input yang bertanda merah.
                </div>
            @endif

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
                    <div class="lg:col-span-2">
                        <div class="flex items-center justify-between"><label for="registration-patient" class="text-sm font-semibold text-slate-700">Pasien</label><a href="{{ route('kasir.pasien.create') }}" class="text-xs font-semibold text-teal-600 hover:text-teal-700">+ Pasien Baru</a></div>
                        <select id="registration-patient" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                            <option value="">Pilih pasien</option>
                            @foreach ($pasiens as $pasien)<option value="{{ $pasien->id_pasien }}" @selected($sharedPatient === $pasien->id_pasien)>{{ $pasien->nama_pasien }} ({{ $pasien->no_rm ?? $pasien->id_pasien }})</option>@endforeach
                        </select>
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
                    async function loadSessions() { session.innerHTML = '<option value="">Memuat sesi praktik...</option>'; session.disabled = true; submit.disabled = true; message.textContent = ''; if (!doctor?.value || !date?.value) { session.innerHTML = '<option value="">Pilih dokter dan tanggal terlebih dahulu</option>'; return; } try { const response = await fetch(endpoint + '?id_dokter=' + encodeURIComponent(doctor.value) + '&service_date=' + encodeURIComponent(date.value), {headers: {'Accept':'application/json'}}); if (!response.ok) throw new Error(); const payload = await response.json(); session.innerHTML = '<option value="">Pilih jam praktik</option>'; payload.data.forEach((item) => { const option = document.createElement('option'); option.value = item.schedule_id; option.textContent = item.label + (item.capacity.configured ? ' · Estimasi ' + item.capacity.used + '/' + item.capacity.capacity + ' pasien' : '') + (item.capacity.exceeded ? ' · ' + item.capacity.warning : ''); session.appendChild(option); }); session.disabled = payload.data.length === 0; submit.disabled = payload.data.length === 0; if (!payload.data.length) message.textContent = 'Tidak ada sesi praktik yang tersedia pada tanggal tersebut.'; } catch (e) { session.innerHTML = '<option value="">Sesi tidak tersedia</option>'; message.textContent = 'Sesi praktik tidak dapat dimuat.'; } }
                    date?.addEventListener('change', loadSessions); setDoctorMode(@js($initialMode === 'reservation' ? 'reservation' : 'walk_in')); loadSessions();
                })();
            </script>

            @php
                $queueNumbers = \App\View\QueueNumber::forRegistrations($reservations, session('reservation_success.id_registrasi'));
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

            <div id="queue-section" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between"><div><h3 class="text-sm font-semibold text-slate-800">Antrean</h3><p class="text-xs text-slate-500">Daftar pasien pada sesi yang sedang aktif.</p></div><span class="text-xs text-slate-500">{{ $reservations->count() }} data</span></div>
                @if ($reservationGroups->isEmpty())
                    <div class="mt-4 rounded-lg border border-dashed border-slate-200 px-4 py-8 text-center text-sm text-slate-500">Belum ada antrean pada sesi yang sedang aktif.</div>
                @else
                    <div class="mt-4 space-y-5">
                        @foreach ($reservationGroups->groupBy(fn ($group) => $group->first()->id_dokter) as $doctorId => $doctorSessions)
                            <section class="space-y-3" data-queue-doctor="{{ $doctorId }}">
                                <h4 class="font-semibold text-slate-800">{{ $doctorSessions->first()->first()->dokter?->user?->name ?? $doctorId }}</h4>
                                @foreach ($doctorSessions as $group)
                                    @php
                                        $session = $group->first();
                                    @endphp
                                    <section class="overflow-hidden rounded-lg border border-slate-200" data-queue-group data-schedule-id="{{ $session->doctor_practice_schedule_id }}" data-service-date="{{ $session->service_date->toDateString() }}">
                                        <div class="flex flex-wrap items-center justify-between gap-3 bg-slate-50 px-4 py-3">
                                            <div>
                                                <h5 class="text-sm font-semibold text-slate-800">Sesi {{ $session->session_start_at->format('H:i') }}–{{ $session->session_end_at->format('H:i') }}@if (! $session->session_start_at->isSameDay($session->session_end_at)) (+1 hari)@endif</h5>
                                                <p class="mt-1 text-xs text-slate-500">{{ $session->service_date->format('d-m-Y') }}</p>
                                            </div>
                                            <span class="text-xs text-slate-500">{{ $group->count() }} pasien</span>
                                        </div>
                                        <div class="overflow-x-auto"><table class="min-w-full divide-y divide-slate-200 text-sm"><thead class="bg-white"><tr><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Antrean</th><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Pasien</th><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th><th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th></tr></thead><tbody class="divide-y divide-slate-100 bg-white">
                                            @foreach ($group as $registration)
                                                @php
                                                    $attendanceLabel = $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED ? 'Hadir' : 'Belum Hadir';
                                                    $queueLabel = match ($registration->queue_status) {
                                                        \App\Models\VisitRegistration::QUEUE_WAITING => 'Menunggu',
                                                        \App\Models\VisitRegistration::QUEUE_CALLED => 'Dipanggil',
                                                        \App\Models\VisitRegistration::QUEUE_SKIPPED => 'Dilewati',
                                                        \App\Models\VisitRegistration::QUEUE_IN_SERVICE => 'Sedang Diperiksa',
                                                        \App\Models\VisitRegistration::QUEUE_COMPLETED => 'Selesai',
                                                        default => 'Tidak Aktif',
                                                    };
                                                @endphp
                                                <tr data-registration-id="{{ $registration->id_registrasi }}"><td class="px-4 py-3 font-semibold text-slate-700">{{ $queueNumbers->format($registration) }}</td><td class="px-4 py-3 text-slate-700">{{ $registration->pasien?->nama_pasien ?? '-' }}</td><td class="px-4 py-3 text-slate-700">{{ $attendanceLabel }} • {{ $queueLabel }}</td><td class="px-4 py-3 text-right"><div class="flex flex-wrap justify-end gap-2">
                                                    <?php if ($registration->source === \App\Models\VisitRegistration::SOURCE_RESERVATION && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_NOT_ARRIVED && in_array($registration->queue_status, \App\Models\VisitRegistration::ACTIVE_QUEUE_STATUSES, true)): ?>
                                                        <button type="button" data-open-attendance-modal data-check-in-url="{{ route('kasir.pendaftaran.registration.check-in', $registration) }}" data-registration-id="{{ $registration->id_registrasi }}" data-patient="{{ $registration->pasien?->nama_pasien ?? '-' }}" data-doctor="{{ $registration->dokter?->user?->name ?? $registration->id_dokter }}" data-session="{{ $registration->service_date->format('d-m-Y').' · '.$registration->session_start_at->format('H:i').'–'.$registration->session_end_at->format('H:i') }}" data-queue="{{ $queueNumbers->format($registration) }}" class="rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white">Tandai Hadir</button>
                                                    <?php endif; ?>
                                                    <?php if ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_WAITING && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED && in_array($registration->id_registrasi, $callableRegistrationIds, true)): ?>
                                                        <form method="POST" action="{{ route('kasir.pendaftaran.registration.call', $registration) }}">@csrf<button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white">Panggil</button></form>
                                                    <?php elseif ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_CALLED && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED): ?>
                                                        <form method="POST" action="{{ route('kasir.pendaftaran.registration.skip', $registration) }}">@csrf<button type="submit" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-700">Lewati</button></form>
                                                    <?php elseif ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_SKIPPED && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED): ?>
                                                        <form method="POST" action="{{ route('kasir.pendaftaran.registration.requeue', $registration) }}">@csrf<button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white">Masukkan Kembali</button></form>
                                                    <?php endif; ?>
                                                    <?php if ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_WAITING && (! $registration->rme || $registration->rme->status_rme === \App\Models\Rme::STATUS_DRAFT)): ?>
                                                        @php
                                                            $cancelUrl = $registration->rme
                                                                ? route('kasir.pendaftaran.cancel', $registration->rme)
                                                                : route('kasir.pendaftaran.registration.cancel', $registration);
                                                        @endphp
                                                        <button type="button" data-open-cancellation-modal data-cancel-url="{{ $cancelUrl }}" data-registration-id="{{ $registration->id_registrasi }}" data-patient="{{ $registration->pasien?->nama_pasien ?? '-' }}" data-doctor="{{ $registration->dokter?->user?->name ?? $registration->id_dokter }}" data-session="{{ $registration->service_date->format('d-m-Y').' · '.$registration->session_start_at->format('H:i').'–'.$registration->session_end_at->format('H:i') }}" data-queue="{{ $queueNumbers->format($registration) }}" class="rounded-lg border border-red-200 bg-white px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-50">Batalkan Kunjungan</button>
                                                    <?php endif; ?>
                                                </div></td></tr>
                                            @endforeach
                                        </tbody></table></div>
                                    </section>
                                @endforeach
                            </section>
                        @endforeach
                    </div>
                @endif
            </div>

            <div id="cancellation-confirmation-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true" aria-labelledby="cancellation-modal-title">
                <div class="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h3 id="cancellation-modal-title" class="text-lg font-semibold text-slate-800">Batalkan Kunjungan?</h3>
                            <p class="mt-1 text-sm text-slate-500">Kunjungan akan ditandai sebagai dibatalkan. Data registrasi tetap tersimpan.</p>
                        </div>
                        <button type="button" data-close-cancellation-modal class="text-2xl leading-none text-slate-400 hover:text-slate-600" aria-label="Tutup">&times;</button>
                    </div>
                    <dl class="mt-5 grid gap-3 text-sm sm:grid-cols-2">
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Pasien</dt><dd data-cancellation-patient class="mt-1 text-slate-800"></dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Dokter</dt><dd data-cancellation-doctor class="mt-1 text-slate-800"></dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Tanggal / Jam Praktik</dt><dd data-cancellation-session class="mt-1 text-slate-800"></dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Nomor Antrean</dt><dd data-cancellation-queue class="mt-1 text-slate-800"></dd></div>
                        <div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">ID Registrasi</dt><dd data-cancellation-registration class="mt-1 font-mono text-slate-800"></dd></div>
                    </dl>
                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button" data-close-cancellation-modal class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Kembali</button>
                        <form method="POST" data-cancellation-form>@csrf<button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white">Batalkan Kunjungan</button></form>
                    </div>
                </div>
            </div>

            <div id="attendance-confirmation-modal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true" aria-labelledby="attendance-modal-title">
                <div class="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h3 id="attendance-modal-title" class="text-lg font-semibold text-slate-800">Konfirmasi Kehadiran</h3>
                            <p class="mt-1 text-sm text-slate-500">Pastikan data reservasi sesuai dengan pasien yang datang.</p>
                        </div>
                        <button type="button" data-close-attendance-modal class="text-2xl leading-none text-slate-400 hover:text-slate-600" aria-label="Tutup">&times;</button>
                    </div>
                    <dl class="mt-5 grid gap-3 text-sm sm:grid-cols-2">
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Pasien</dt><dd data-attendance-patient class="mt-1 text-slate-800"></dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Dokter</dt><dd data-attendance-doctor class="mt-1 text-slate-800"></dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Tanggal / Jam Praktik</dt><dd data-attendance-session class="mt-1 text-slate-800"></dd></div>
                        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Nomor Antrean</dt><dd data-attendance-queue class="mt-1 text-slate-800"></dd></div>
                        <div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">ID Reservasi</dt><dd data-attendance-registration class="mt-1 font-mono text-slate-800"></dd></div>
                    </dl>
                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button" data-close-attendance-modal class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Batal</button>
                        <form method="POST" data-attendance-form>@csrf<button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white">Konfirmasi Hadir</button></form>
                    </div>
                </div>
            </div>

            <script>
                (() => {
                    const modal = document.getElementById('attendance-confirmation-modal');
                    const form = modal?.querySelector('[data-attendance-form]');
                    if (!modal || !form) return;
                    const close = () => { modal.classList.add('hidden'); modal.classList.remove('flex'); };
                    document.querySelectorAll('[data-open-attendance-modal]').forEach((button) => button.addEventListener('click', () => {
                        form.action = button.dataset.checkInUrl;
                        modal.querySelector('[data-attendance-patient]').textContent = button.dataset.patient || '-';
                        modal.querySelector('[data-attendance-doctor]').textContent = button.dataset.doctor || '-';
                        modal.querySelector('[data-attendance-session]').textContent = button.dataset.session || '-';
                        modal.querySelector('[data-attendance-queue]').textContent = button.dataset.queue || '-';
                        modal.querySelector('[data-attendance-registration]').textContent = button.dataset.registrationId || '-';
                        modal.classList.remove('hidden'); modal.classList.add('flex');
                    }));
                    modal.querySelectorAll('[data-close-attendance-modal]').forEach((button) => button.addEventListener('click', close));
                    modal.addEventListener('click', (event) => { if (event.target === modal) close(); });
                    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !modal.classList.contains('hidden')) close(); });
                })();
            </script>

            <script>
                (() => {
                    const modal = document.getElementById('cancellation-confirmation-modal');
                    const form = modal?.querySelector('[data-cancellation-form]');
                    if (!modal || !form) return;
                    const close = () => { modal.classList.add('hidden'); modal.classList.remove('flex'); };
                    document.querySelectorAll('[data-open-cancellation-modal]').forEach((button) => button.addEventListener('click', () => {
                        form.action = button.dataset.cancelUrl;
                        modal.querySelector('[data-cancellation-patient]').textContent = button.dataset.patient || '-';
                        modal.querySelector('[data-cancellation-doctor]').textContent = button.dataset.doctor || '-';
                        modal.querySelector('[data-cancellation-session]').textContent = button.dataset.session || '-';
                        modal.querySelector('[data-cancellation-queue]').textContent = button.dataset.queue || '-';
                        modal.querySelector('[data-cancellation-registration]').textContent = button.dataset.registrationId || '-';
                        modal.classList.remove('hidden'); modal.classList.add('flex');
                    }));
                    modal.querySelectorAll('[data-close-cancellation-modal]').forEach((button) => button.addEventListener('click', close));
                    modal.addEventListener('click', (event) => { if (event.target === modal) close(); });
                    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !modal.classList.contains('hidden')) close(); });
                })();
            </script>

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
