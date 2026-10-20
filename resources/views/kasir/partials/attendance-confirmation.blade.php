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
