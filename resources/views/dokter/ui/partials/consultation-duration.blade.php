<div class="mt-3 rounded-lg border border-slate-200 p-3" data-consultation-timer>
    <p class="text-xs font-semibold text-slate-600">Waktu Pemeriksaan</p>
    @if ($consultationDuration && $consultationDuration['remaining_seconds'] !== null)
        <p class="mt-1 text-xl font-semibold tabular-nums {{ $consultationDuration['state'] === 'exceeded' ? 'text-red-700' : ($consultationDuration['state'] === 'approaching' ? 'text-amber-700' : 'text-slate-900') }}" data-countdown>{{ $consultationDuration['countdown_display'] }}</p>
        <p class="text-xs text-slate-500">Estimasi: ±{{ $consultationDuration['estimate_minutes'] }} menit</p>
        <p class="text-xs {{ $consultationDuration['state'] === 'exceeded' ? 'text-red-700' : 'text-amber-700' }}" data-duration-message>{{ $consultationDuration['state'] === 'exceeded' ? 'Melebihi estimasi durasi' : ($consultationDuration['state'] === 'approaching' ? 'Mendekati estimasi durasi' : '') }}</p>
    @else
        <p class="text-sm text-slate-500">{{ $consultationDuration && ! $consultationDuration['estimate_minutes'] ? 'Estimasi durasi belum diatur' : 'Durasi tidak tersedia' }}</p>
    @endif
</div>
@if ($consultationDuration && $consultationDuration['remaining_seconds'] !== null)
    <script>
        (() => {
            const data = @json($consultationDuration);
            const card = document.querySelector('[data-consultation-timer]');
            const clock = card.querySelector('[data-countdown]');
            const message = card.querySelector('[data-duration-message]');
            const loadedAt = performance.now();
            const initialElapsed = Math.max(0, (Date.parse(data.server_now) - Date.parse(data.started_at)) / 1000);
            function formatCountdown(seconds) {
                const absolute = Math.abs(seconds);
                const hours = Math.floor(absolute / 3600);
                const minutes = String(Math.floor((absolute % 3600) / 60)).padStart(2, '0');
                const remainder = String(absolute % 60).padStart(2, '0');
                return (seconds < 0 ? '-' : '') + (hours > 0 ? hours + ':' : '') + minutes + ':' + remainder;
            }
            function render() {
                const elapsed = Math.floor(data.running ? initialElapsed + (performance.now() - loadedAt) / 1000 : data.elapsed_seconds);
                const remaining = data.estimate_minutes * 60 - elapsed;
                clock.textContent = formatCountdown(remaining);
                const exceeded = remaining <= 0;
                const approaching = !exceeded && remaining * 5 <= data.estimate_minutes * 60;
                clock.classList.remove('text-slate-900', 'text-amber-700', 'text-red-700');
                clock.classList.add(exceeded ? 'text-red-700' : approaching ? 'text-amber-700' : 'text-slate-900');
                message.className = exceeded ? 'text-xs text-red-700' : 'text-xs text-amber-700';
                message.textContent = exceeded ? 'Melebihi estimasi durasi' : approaching ? 'Mendekati estimasi durasi' : '';
            }
            render();
            if (data.running) window.setInterval(render, 1000);
        })();
    </script>
@endif
