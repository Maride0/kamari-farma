<x-app-layout title="Antrean">
    <x-ui.page-header title="Antrean" subtitle="Antrean pasien per dokter dan sesi praktik">
        <x-slot name="actions"><x-ui.button href="{{ route('kasir.pendaftaran.index') }}" variant="secondary">Pendaftaran</x-ui.button></x-slot>
    </x-ui.page-header>
    <section class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Ringkasan antrean">
        @foreach ([['waiting', 'Menunggu Dipanggil', 'text-amber-700'], ['called', 'Sedang Dipanggil', 'text-blue-700'], ['examining', 'Sedang Diperiksa', 'text-teal-700'], ['absent', 'Belum Hadir', 'text-slate-700']] as [$key, $label, $color])
            <x-ui.card padding="p-4"><h2 class="text-sm font-medium text-slate-600">{{ $label }}</h2><p class="mt-2 text-3xl font-semibold {{ $color }}" data-queue-kpi="{{ $key }}">{{ (int) $queueKpis->$key }}</p></x-ui.card>
        @endforeach
    </section>
    <form method="GET" class="mb-4 flex flex-wrap items-end gap-2">
        <div class="flex-1"><label for="queue-search" class="text-sm font-medium">Cari pasien</label>
        <input id="queue-search" name="q" maxlength="100" value="{{ request('q') }}" placeholder="Nama, No. RM, atau kode/nomor antrean" class="mt-1 w-full rounded-lg border-slate-300 text-sm"></div>
        <button class="rounded-lg bg-teal-700 px-4 py-2 text-sm text-white">Cari</button>
        <a href="{{ route('kasir.antrean.index') }}" class="rounded-lg border px-4 py-2 text-sm">Reset</a>
    </form>
    @php $queueNumbers = \App\View\QueueNumber::forRegistrations($reservations); @endphp
    @include('kasir.partials.queue-management')
</x-app-layout>
