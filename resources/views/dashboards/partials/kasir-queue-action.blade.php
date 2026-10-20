@if (! $registration->isExpiredReservation() && ($action = $queueActions[$registration->id_registrasi] ?? null))
    @if ($action['label'] === 'Tandai Hadir')
        <button type="button" data-open-attendance-modal data-check-in-url="{{ route('kasir.pendaftaran.registration.check-in', $registration) }}" data-registration-id="{{ $registration->id_registrasi }}" data-patient="{{ $registration->pasien?->nama_pasien ?? '-' }}" data-rm="{{ $registration->pasien?->no_rm ?? '-' }}" data-doctor="{{ $registration->dokter?->user?->name ?? $registration->id_dokter }}" data-session="{{ $registration->service_date->format('d-m-Y').' · '.$registration->session_start_at->format('H:i').'–'.$registration->session_end_at->format('H:i').(! $registration->session_start_at->isSameDay($registration->session_end_at) ? ' (+1 hari)' : '') }}" data-queue="{{ $queueCodes->format($registration) }}" class="rounded-lg bg-teal-600 px-3 py-2 text-xs font-semibold text-white">Tandai Hadir</button>
    @else
    <form method="POST" data-queue-action action="{{ route($action['route'], $registration) }}">
        @csrf
        <button type="submit" class="inline-flex rounded-lg bg-blue-700 px-3 py-2 text-xs font-semibold text-white hover:bg-blue-800 focus:outline-none focus:ring-2 focus:ring-blue-500/30">{{ $action['label'] }}</button>
    </form>
    @endif
@endif
