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
                                                <tr data-registration-id="{{ $registration->id_registrasi }}"><td class="px-4 py-3 font-semibold text-slate-700">{{ $queueNumbers->format($registration) }}</td><td class="px-4 py-3 text-slate-700">{{ $registration->pasien?->nama_pasien ?? '-' }}</td><td class="px-4 py-3 text-slate-700">{{ \App\Services\KasirDashboardService::queueStatus($registration) }}</td><td class="px-4 py-3 text-right"><div class="flex flex-wrap justify-end gap-2">
                                                    <?php if (! $registration->isExpiredReservation() && $registration->session_start_at <= $at && $registration->source === \App\Models\VisitRegistration::SOURCE_RESERVATION && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_NOT_ARRIVED && in_array($registration->queue_status, \App\Models\VisitRegistration::ACTIVE_QUEUE_STATUSES, true)): ?>
                                                        <button type="button" data-open-attendance-modal data-check-in-url="{{ route('kasir.pendaftaran.registration.check-in', $registration) }}" data-registration-id="{{ $registration->id_registrasi }}" data-patient="{{ $registration->pasien?->nama_pasien ?? '-' }}" data-rm="{{ $registration->pasien?->no_rm ?? '-' }}" data-doctor="{{ $registration->dokter?->user?->name ?? $registration->id_dokter }}" data-session="{{ $registration->service_date->format('d-m-Y').' · '.$registration->session_start_at->format('H:i').'–'.$registration->session_end_at->format('H:i') }}" data-queue="{{ $queueNumbers->format($registration) }}" class="rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white">Tandai Hadir</button>
                                                    <?php endif; ?>
                                                    <?php if ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_WAITING && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED && in_array($registration->id_registrasi, $callableRegistrationIds, true)): ?>
                                                        <form method="POST" data-queue-action action="{{ route('kasir.pendaftaran.registration.call', $registration) }}">@csrf<button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white">Panggil</button></form>
                                                    <?php elseif ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_CALLED && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED): ?>
                                                        <form method="POST" data-queue-action action="{{ route('kasir.pendaftaran.registration.skip', $registration) }}">@csrf<button type="submit" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-700">Lewati</button></form>
                                                    <?php elseif ($registration->queue_status === \App\Models\VisitRegistration::QUEUE_SKIPPED && $registration->attendance_status === \App\Models\VisitRegistration::ATTENDANCE_ARRIVED): ?>
                                                        <form method="POST" data-queue-action action="{{ route('kasir.pendaftaran.registration.requeue', $registration) }}">@csrf<button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white">Masukkan Kembali</button></form>
                                                    <?php endif; ?>
                                                    <?php if (! $registration->isExpiredReservation() && $registration->queue_status === \App\Models\VisitRegistration::QUEUE_WAITING && (! $registration->rme || $registration->rme->status_rme === \App\Models\Rme::STATUS_DRAFT)): ?>
                                                        @php
                                                            $cancelUrl = $registration->rme
                                                                ? route('kasir.pendaftaran.cancel', $registration->rme)
                                                                : route('kasir.pendaftaran.registration.cancel', $registration);
                                                        @endphp
                                                        <button type="button" data-open-cancellation-modal data-cancel-url="{{ $cancelUrl }}" data-registration-id="{{ $registration->id_registrasi }}" data-patient="{{ $registration->pasien?->nama_pasien ?? '-' }}" data-rm="{{ $registration->pasien?->no_rm ?? '-' }}" data-doctor="{{ $registration->dokter?->user?->name ?? $registration->id_dokter }}" data-session="{{ $registration->service_date->format('d-m-Y').' · '.$registration->session_start_at->format('H:i').'–'.$registration->session_end_at->format('H:i') }}" data-queue="{{ $queueNumbers->format($registration) }}" class="rounded-lg border border-red-200 bg-white px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-50">Batalkan Kunjungan</button>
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
                        <form method="POST" data-queue-action data-cancellation-form>@csrf<button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white">Batalkan Kunjungan</button></form>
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
                    @include('kasir.partials.reservation-details', ['reservation' => null])
                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button" data-close-attendance-modal class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">Batal</button>
                        <form method="POST" data-queue-action data-attendance-form>@csrf<button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white">Konfirmasi Hadir</button></form>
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
                        modal.querySelector('[data-attendance-rm]').textContent = button.dataset.rm || '-';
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

