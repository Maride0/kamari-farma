<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Antrean Obat</h2></x-slot>
    <div class="py-6"><div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="mb-4 flex flex-wrap gap-2">
            <a class="rounded-lg px-3 py-2 text-sm {{ $status === 'active' ? 'bg-blue-600 text-white' : 'bg-white text-slate-700 ring-1 ring-slate-200' }}" href="{{ route('apoteker.queue.index') }}">Aktif</a>
            @foreach ([\App\Models\PrescriptionPickupQueue::STATUS_COMPLETED => 'Diserahkan', \App\Models\PrescriptionPickupQueue::STATUS_CANCELLED => 'Dibatalkan'] as $value => $label)
                <a class="rounded-lg px-3 py-2 text-sm {{ $status === $value ? 'bg-blue-600 text-white' : 'bg-white text-slate-700 ring-1 ring-slate-200' }}" href="{{ route('apoteker.queue.index', ['status' => $value]) }}">{{ $label }}</a>
            @endforeach
        </div>
        <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50"><tr><th class="px-4 py-3 text-left">No. Antrean</th><th class="px-4 py-3 text-left">Pasien</th><th class="px-4 py-3 text-left">Dokter</th><th class="px-4 py-3 text-left">Masuk</th><th class="px-4 py-3 text-left">Status</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($queues as $queue)
                    <tr class="hover:bg-slate-50"><td class="px-4 py-3 font-semibold"><a class="text-blue-700" href="{{ route('apoteker.queue.show', $queue) }}">{{ str_pad($queue->queue_number, 3, '0', STR_PAD_LEFT) }}</a></td><td class="px-4 py-3">{{ $queue->transaksi?->pasien?->nama_pasien ?? '-' }}</td><td class="px-4 py-3">{{ $queue->transaksi?->dokter?->nama_dokter ?? '-' }}</td><td class="px-4 py-3">{{ $queue->queued_at?->format('d M Y H:i') }}</td><td class="px-4 py-3">{{ \App\Http\Controllers\Apoteker\PharmacyQueueController::label($queue->status) }}</td></tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-8 text-center text-slate-500">Belum ada antrean pada tampilan ini.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div></div>
</x-app-layout>
