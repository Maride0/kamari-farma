{{-- Shared reservation identity: dashboard check-in card and queue confirmation. --}}
<dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
    <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Pasien</dt><dd data-attendance-patient class="mt-1 text-slate-800">{{ $reservation?->pasien?->nama_pasien ?? '' }}</dd></div>
    <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">No. RM</dt><dd data-attendance-rm class="mt-1 text-slate-800">{{ $reservation?->pasien?->no_rm ?? '' }}</dd></div>
    <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Dokter</dt><dd data-attendance-doctor class="mt-1 text-slate-800">{{ $reservation?->dokter?->user?->name ?? $reservation?->id_dokter ?? '' }}</dd></div>
    <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Tanggal / Jam Praktik</dt><dd data-attendance-session class="mt-1 text-slate-800">@if ($reservation){{ $reservation->service_date->format('d-m-Y') }} · {{ $reservation->session_start_at->format('H:i') }}–{{ $reservation->session_end_at->format('H:i') }}@if (! $reservation->session_start_at->isSameDay($reservation->session_end_at)) (+1 hari)@endif @endif</dd></div>
    <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Nomor Antrean</dt><dd data-attendance-queue class="mt-1 font-semibold text-slate-800">{{ $reservationQueueCode ?? '' }}</dd></div>
    <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">ID Reservasi</dt><dd data-attendance-registration class="mt-1 font-mono text-slate-800">{{ $reservation?->id_registrasi ?? '' }}</dd></div>
</dl>
