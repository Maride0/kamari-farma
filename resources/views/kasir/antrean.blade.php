<x-app-layout title="Antrean">
    <x-ui.page-header title="Antrean" subtitle="Antrean pasien per dokter dan sesi praktik">
        <x-slot name="actions"><x-ui.button href="{{ route('kasir.pendaftaran.index') }}" variant="secondary">Pendaftaran</x-ui.button></x-slot>
    </x-ui.page-header>
    @php $queueNumbers = \App\View\QueueNumber::forRegistrations($reservations); @endphp
    @include('kasir.partials.queue-management')
</x-app-layout>
