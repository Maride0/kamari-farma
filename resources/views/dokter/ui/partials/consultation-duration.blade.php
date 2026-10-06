<div class="mt-3 rounded-lg border border-slate-200 p-3" data-consultation-timer>
    <p class="text-xs font-semibold text-slate-600">Waktu Pemeriksaan</p>
    @if ($consultationDuration && $consultationDuration['elapsed_seconds'] !== null)
        <p class="mt-1 text-xl font-semibold tabular-nums" data-elapsed>{{ sprintf('%02d:%02d', intdiv($consultationDuration['elapsed_seconds'], 60), $consultationDuration['elapsed_seconds'] % 60) }}</p>
        <p class="text-xs text-slate-500">{{ $consultationDuration['estimate_minutes'] ? 'Estimasi: ±'.$consultationDuration['estimate_minutes'].' menit' : 'Estimasi durasi belum diatur' }}</p>
        <p class="text-xs" data-duration-message></p>
    @else
        <p class="text-sm text-slate-500">Durasi tidak tersedia</p>
    @endif
</div>
@if ($consultationDuration && $consultationDuration['elapsed_seconds'] !== null)
    <script>
        (() => {
            const data = @json($consultationDuration);
            const card = document.querySelector('[data-consultation-timer]');
            const clock = card.querySelector('[data-elapsed]');
            const message = card.querySelector('[data-duration-message]');
            const loadedAt = performance.now();
            const initialElapsed = Math.max(0, (Date.parse(data.server_now) - Date.parse(data.started_at)) / 1000);
            function render() {
                const elapsed = Math.floor(data.running ? initialElapsed + (performance.now() - loadedAt) / 1000 : data.elapsed_seconds);
                clock.textContent = String(Math.floor(elapsed / 60)).padStart(2, '0') + ':' + String(elapsed % 60).padStart(2, '0');
                const ratio = data.estimate_minutes ? elapsed / (data.estimate_minutes * 60) : 0;
                clock.classList.remove('text-slate-900', 'text-amber-700', 'text-red-700');
                clock.classList.add(ratio >= 1 ? 'text-red-700' : ratio >= 0.8 ? 'text-amber-700' : 'text-slate-900');
                message.className = ratio >= 1 ? 'text-xs text-red-700' : 'text-xs text-amber-700';
                message.textContent = ratio >= 1 ? 'Melebihi estimasi durasi' : ratio >= 0.8 ? 'Mendekati estimasi durasi' : '';
            }
            render();
            if (data.running) window.setInterval(render, 1000);
        })();
    </script>
@endif
