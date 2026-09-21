<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-slate-800">Pendaftaran Pasien</h2>
            <div class="text-xs text-slate-500">Buat kunjungan draft untuk dokter</div>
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

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="POST" action="{{ route('kasir.pendaftaran.store') }}" class="grid gap-4 lg:grid-cols-2">
                    @csrf
                    <div class="lg:col-span-2">
                        <div class="flex items-center justify-between">
                            <label class="text-sm font-semibold text-slate-700">Pasien</label>
                            <a href="{{ route('kasir.pasien.create') }}" class="text-xs font-semibold text-teal-600 hover:text-teal-700">
                                + Pasien Baru
                            </a>
                        </div>
                        <select
                            name="id_pasien"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Pilih pasien</option>
                            @foreach ($pasiens as $pasien)
                                <option value="{{ $pasien->id_pasien }}" @selected(old('id_pasien') === $pasien->id_pasien)>
                                    {{ $pasien->nama_pasien }} ({{ $pasien->no_rm ?? $pasien->id_pasien }})
                                </option>
                            @endforeach
                        </select>
                        @error('id_pasien')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                        @if ($pasiens->isEmpty())
                            <p class="mt-2 text-xs text-amber-600">Belum ada pasien. Tambahkan pasien terlebih dahulu.</p>
                        @endif
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700">Dokter</label>
                        @php
                            $doctorTodayHours = $onDuty->mapWithKeys(function ($row) {
                                return [$row['doctor']->id_dokter => collect($row['intervals'])->map(function ($interval) {
                                    $label = $interval['start']->format('H:i').'–'.$interval['end']->format('H:i');
                                    $label .= $interval['start']->isSameDay($interval['end']) ? '' : ' (+1 hari)';
                                    if ($interval['capacity']['configured']) {
                                        $label .= $interval['capacity']['full']
                                            ? ' · Penuh '.$interval['capacity']['used'].'/'.$interval['capacity']['capacity']
                                            : ' · '.$interval['capacity']['used'].'/'.$interval['capacity']['capacity'].' pasien';
                                    } else {
                                        $label .= ' · Kapasitas belum diatur';
                                    }
                                    return $label;
                                })->values()->all()];
                            })->all();
                        @endphp
                        <select
                            id="registration-doctor"
                            name="id_dokter" required @disabled($onDuty->isEmpty())
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >
                            <option value="">Pilih dokter</option>
                            @foreach ($onDuty as $row)
                                <option value="{{ $row['doctor']->id_dokter }}" @selected(old('id_dokter') === $row['doctor']->id_dokter)>
                                    {{ $row['doctor']->user?->name ?? $row['doctor']->id_dokter }}
                                </option>
                            @endforeach
                        </select>
                        <p id="registration-doctor-hours" class="mt-2 text-xs text-slate-500" @if ($onDuty->isEmpty()) hidden @endif>
                            Jam praktik hari ini: <span data-doctor-hours></span>
                        </p>
                        @error('id_dokter')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700">Waktu Pendaftaran</label>
                        <p class="mt-2 text-sm text-slate-700">Dicatat otomatis saat disimpan ({{ config('app.timezone') }}).</p>
                        <p class="text-xs text-slate-500">Tanggal saat ini: {{ $at->format('d-m-Y') }}</p>
                    </div>

                    <div class="lg:col-span-2">
                        <label class="text-sm font-semibold text-slate-700">Keluhan (opsional)</label>
                        <textarea
                            name="keluhan"
                            rows="3"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        >{{ old('keluhan') }}</textarea>
                        @error('keluhan')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="lg:col-span-2 flex items-center justify-end">
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-700"
                            @disabled($pasiens->isEmpty() || $onDuty->isEmpty())
                        >
                            Simpan Pendaftaran
                        </button>
                    </div>
                </form>
            </div>

            @if (session('reservation_success'))
                @php
                    $reservationSuccess = session('reservation_success');
                @endphp
                <div class="rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-teal-800">
                    <p class="font-semibold">Reservasi berhasil.</p>
                    <p class="mt-1">ID Reservasi: <span class="font-mono">{{ $reservationSuccess['id_registrasi'] }}</span> · Nomor Antrean: <strong>{{ $reservationSuccess['queue_number'] }}</strong></p>
                    <p>{{ $reservationSuccess['doctor'] }} · {{ $reservationSuccess['service_date'] }} · {{ $reservationSuccess['session'] }}</p>
                </div>
            @endif

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <h3 class="text-sm font-semibold text-slate-800">Reservasi</h3>
                <p class="mt-1 text-xs text-slate-500">Buat reservasi telepon untuk sesi praktik yang tersedia. Pasien belum dianggap hadir.</p>
                <form method="POST" action="{{ route('kasir.pendaftaran.reservasi.store') }}" class="mt-4 grid gap-4 lg:grid-cols-2">
                    @csrf
                    <div>
                        <label for="reservation-patient" class="text-sm font-semibold text-slate-700">Pasien</label>
                        <select id="reservation-patient" name="reservation_id_pasien" required class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                            <option value="">Pilih pasien</option>
                            @foreach ($pasiens as $pasien)
                                <option value="{{ $pasien->id_pasien }}">{{ $pasien->nama_pasien }} ({{ $pasien->no_rm ?? $pasien->id_pasien }})</option>
                            @endforeach
                        </select>
                        @error('reservation_id_pasien')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="reservation-doctor" class="text-sm font-semibold text-slate-700">Dokter</label>
                        <select id="reservation-doctor" name="reservation_id_dokter" required class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                            <option value="">Pilih dokter</option>
                            @foreach ($dokters as $dokter)
                                <option value="{{ $dokter->id_dokter }}">{{ $dokter->user?->name ?? $dokter->id_dokter }}</option>
                            @endforeach
                        </select>
                        @error('reservation_id_dokter')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="reservation-date" class="text-sm font-semibold text-slate-700">Tanggal Kunjungan</label>
                        <input id="reservation-date" type="date" name="service_date" min="{{ $today }}" value="{{ old('service_date', $today) }}" required class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">
                        @error('service_date')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="reservation-session" class="text-sm font-semibold text-slate-700">Jam Praktik</label>
                        <select id="reservation-session" name="doctor_practice_schedule_id" required disabled class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700"><option value="">Pilih dokter dan tanggal terlebih dahulu</option></select>
                        @error('doctor_practice_schedule_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                        <p id="reservation-session-message" class="mt-1 text-xs text-slate-500"></p>
                    </div>
                    <div class="lg:col-span-2 flex justify-end"><button type="submit" id="reservation-submit" class="inline-flex items-center rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-700">Simpan Reservasi</button></div>
                </form>
            </div>

            <script>
                (() => {
                    const doctor = document.getElementById('reservation-doctor');
                    const date = document.getElementById('reservation-date');
                    const session = document.getElementById('reservation-session');
                    const submit = document.getElementById('reservation-submit');
                    const message = document.getElementById('reservation-session-message');
                    const endpoint = @json(route('kasir.pendaftaran.sessions'));
                    const load = async () => {
                        session.innerHTML = '<option value="">Memuat sesi praktik...</option>';
                        session.disabled = true; submit.disabled = true; message.textContent = '';
                        if (!doctor.value || !date.value) { session.innerHTML = '<option value="">Pilih dokter dan tanggal terlebih dahulu</option>'; return; }
                        try {
                            const response = await fetch(endpoint + '?id_dokter=' + encodeURIComponent(doctor.value) + '&service_date=' + encodeURIComponent(date.value), { headers: { 'Accept': 'application/json' } });
                            if (!response.ok) throw new Error();
                            const payload = await response.json();
                            session.innerHTML = '<option value="">Pilih jam praktik</option>';
                            payload.data.forEach((item) => { const option = document.createElement('option'); option.value = item.schedule_id; const capacity = item.capacity; option.textContent = capacity.configured ? (capacity.full ? item.label + ' · Penuh • ' + capacity.used + ' / ' + capacity.capacity + ' pasien' : item.label + ' · ' + capacity.used + ' / ' + capacity.capacity + ' pasien · Tersisa ' + capacity.remaining) : item.label + ' · Kapasitas belum diatur'; option.disabled = capacity.full; session.appendChild(option); });
                            const selectable = payload.data.some((item) => !item.capacity.full);
                            session.disabled = payload.data.length === 0; submit.disabled = !selectable;
                            if (!payload.data.length) message.textContent = 'Tidak ada sesi praktik yang tersedia pada tanggal tersebut.';
                        } catch (error) { session.innerHTML = '<option value="">Sesi tidak tersedia</option>'; message.textContent = 'Sesi praktik tidak dapat dimuat.'; }
                    };
                    doctor.addEventListener('change', load); date.addEventListener('change', load); load();
                })();
            </script>

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between"><div><h3 class="text-sm font-semibold text-slate-800">Antrean operasional</h3><p class="text-xs text-slate-500">Reservasi dan walk-in pada sesi yang masih aktif.</p></div><span class="text-xs text-slate-500">{{ $reservations->count() }} data</span></div>
                <div class="mt-4 overflow-x-auto"><table class="min-w-full divide-y divide-slate-200 text-sm"><thead class="bg-slate-50"><tr><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">ID Registrasi</th><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Antrean</th><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Pasien / Dokter</th><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Tanggal / Jam</th><th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th><th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th></tr></thead><tbody class="divide-y divide-slate-100 bg-white">
                    <?php if ($reservations->isEmpty()): ?>
                        <tr><td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">Belum ada antrean operasional.</td></tr>
                    <?php else: ?>
                    <?php foreach ($reservations as $registration): ?>
                        @php
                            $attendanceLabel = $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED ? 'Hadir' : 'Belum Hadir';
                            $queueLabel = match ($registration->queue_status) {
                                \App\Models\VisitRegistration::QUEUE_WAITING => 'Menunggu',
                                \App\Models\VisitRegistration::QUEUE_CALLED => 'Dipanggil',
                                \App\Models\VisitRegistration::QUEUE_SKIPPED => 'Dilewati',
                                \App\Models\VisitRegistration::QUEUE_IN_SERVICE => 'Sedang Diperiksa',
                                default => 'Tidak Aktif',
                            };
                        @endphp
                        <tr><td class="px-4 py-3 font-mono text-xs text-slate-600">{{ $registration->id_registrasi }}</td><td class="px-4 py-3 font-semibold text-slate-700">{{ $registration->queue_number }}</td><td class="px-4 py-3 text-slate-700"><div>{{ $registration->pasien?->nama_pasien ?? '-' }}</div><div class="text-xs text-slate-500">{{ $registration->dokter?->user?->name ?? $registration->id_dokter }}</div></td><td class="px-4 py-3 text-slate-700">{{ $registration->service_date->format('d-m-Y') }} · {{ $registration->session_start_at->format('H:i') }}–{{ $registration->session_end_at->format('H:i') }}</td><td class="px-4 py-3 text-slate-700">{{ $attendanceLabel }} · {{ $queueLabel }}</td><td class="px-4 py-3 text-right"><div class="flex flex-wrap justify-end gap-2">
                            <?php if ($registration->source === \App\Models\VisitRegistration::SOURCE_RESERVATION && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_NOT_ARRIVED && in_array($registration->queue_status, \App\Models\VisitRegistration::ACTIVE_QUEUE_STATUSES, true)): ?>
                                <form method="POST" action="{{ route('kasir.pendaftaran.registration.check-in', $registration) }}">@csrf<button class="rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white">Tandai Hadir</button></form>
                            <?php endif; ?>
                            <?php if ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_WAITING): ?>
                                <form method="POST" action="{{ route('kasir.pendaftaran.registration.call', $registration) }}">@csrf<button class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white">Panggil</button></form>
                            <?php elseif ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_CALLED && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_NOT_ARRIVED): ?>
                                <form method="POST" action="{{ route('kasir.pendaftaran.registration.skip', $registration) }}">@csrf<button class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-700">Lewati</button></form>
                            <?php elseif ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_SKIPPED && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED): ?>
                                <form method="POST" action="{{ route('kasir.pendaftaran.registration.requeue', $registration) }}">@csrf<button class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white">Masukkan Kembali</button></form>
                            <?php endif; ?>
                        </div></td></tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody></table></div>
            </div>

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

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-slate-800">Kunjungan hari ini (draft)</h3>
                        <p class="text-xs text-slate-500">Daftar kunjungan draft hari ini untuk antrian dokter.</p>
                    </div>
                    <span class="text-xs text-slate-500">{{ $drafts->count() }} data</span>
                </div>

                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">ID RME</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Pasien</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Dokter</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Tanggal</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Status</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            @forelse ($drafts as $draft)
                                <tr>
                                    <td class="px-4 py-3 text-xs font-mono text-slate-600">{{ $draft->id_rme }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">
                                        {{ $draft->pasien?->nama_pasien ?? '-' }}
                                        ({{ $draft->pasien?->no_rm ?? $draft->id_pasien }})
                                    </td>
                                    <td class="px-4 py-3 text-sm text-slate-700">
                                        {{ $draft->dokter?->user?->name ?? $draft->id_dokter }}
                                    </td>
                                    <td class="px-4 py-3 text-sm text-slate-700">{{ $draft->registered_at?->format('d-m-Y H:i:s') ?? $draft->tgl_kunjungan?->format('d-m-Y').' (jam tidak tercatat)' }}</td>
                                    <td class="px-4 py-3 text-sm text-slate-700">{{ $draft->status_rme }}</td>
                                    <td class="px-4 py-3 text-right">
                                        <form
                                            method="POST"
                                            action="{{ route('kasir.pendaftaran.cancel', $draft) }}"
                                            onsubmit="return confirm('Batalkan kunjungan ini? RME yang belum digunakan akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.')"
                                        >
                                            @csrf
                                            <button type="submit" class="inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700 shadow-sm hover:bg-red-100">
                                                Batalkan Kunjungan
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">
                                        Belum ada draft hari ini.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
