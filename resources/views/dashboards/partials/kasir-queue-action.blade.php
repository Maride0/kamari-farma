@if (! $registration->isExpiredReservation() && ($action = $queueActions[$registration->id_registrasi] ?? null))
    <form method="POST" data-queue-action action="{{ route($action['route'], $registration) }}">
        @csrf
        <button type="submit" class="inline-flex rounded-lg bg-blue-700 px-3 py-2 text-xs font-semibold text-white hover:bg-blue-800 focus:outline-none focus:ring-2 focus:ring-blue-500/30">{{ $action['label'] }}</button>
    </form>
@endif
