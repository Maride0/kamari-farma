<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Detail Antrean Obat</h2></x-slot>
    <div class="py-6"><div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        @if (session('status')) <div class="rounded-lg bg-green-50 p-3 text-sm text-green-700">{{ session('status') }}</div> @endif
        @if ($errors->any()) <div class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div> @endif
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200"><div class="flex flex-wrap items-start justify-between gap-4"><div><p class="text-sm text-slate-500">Nomor antrean</p><p class="text-3xl font-bold text-blue-700">{{ str_pad($queue->queue_number, 3, '0', STR_PAD_LEFT) }}</p><p class="text-sm text-slate-500">{{ $queue->queue_date?->format('d M Y') }} · {{ $queue->queued_at?->format('H:i') }}</p></div><div class="text-right"><p class="font-semibold">{{ $queue->transaksi?->pasien?->nama_pasien ?? '-' }}</p><p class="text-sm text-slate-600">Dr. {{ $queue->transaksi?->dokter?->nama_dokter ?? '-' }}</p><p class="text-sm text-slate-600">Resep: {{ $queue->id_eresep ?? '-' }}</p><p class="text-sm text-slate-600">Transaksi: {{ $queue->id_transaksi }}</p><p class="mt-1 font-semibold">{{ \App\Http\Controllers\Apoteker\PharmacyQueueController::label($queue->status) }}</p></div></div></div>
        @if ($hasInvalidDetails)<div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Data obat yang harus disiapkan tidak dapat ditemukan atau tidak sesuai dengan resep transaksi.</div>@endif
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200"><h3 class="text-lg font-semibold">Yang Disiapkan</h3><p class="mb-3 text-sm text-slate-500">Jumlah dan satuan mengikuti barang yang benar-benar dibeli.</p><div class="divide-y divide-slate-100">
            @forelse ($details as $detail)
                <div class="flex flex-wrap justify-between gap-2 py-3"><div><p class="font-medium">{{ $detail->nama_item_snapshot ?? $detail->item?->nama_item ?? '-' }}</p><p class="text-sm text-slate-500">{{ $detail->qty }} {{ $detail->satuan_snapshot ?? '' }}</p></div><div class="text-right text-sm text-slate-600"><p>Instruksi Resep</p><p>{{ $detail->eResepItem?->dosis ?: '—' }}{{ $detail->eResepItem?->aturan_pakai ? ' · '.$detail->eResepItem->aturan_pakai : '' }}</p>@if ($detail->eResepItem?->catatan_item)<p>{{ $detail->eResepItem->catatan_item }}</p>@endif</div></div>
            @empty <p class="py-4 text-sm text-slate-500">Tidak ada detail obat resep yang dapat ditampilkan.</p> @endforelse
        </div></div>
        @php $next = match ($queue->status) { 'waiting' => ['preparing', 'Mulai Siapkan'], 'preparing' => ['ready', 'Tandai Siap Diambil'], 'ready' => ['completed', 'Tandai Sudah Diserahkan'], default => null }; @endphp
        @if ($next && $canAdvance)<form method="POST" action="{{ route('apoteker.queue.transition', $queue) }}" class="flex justify-end">@csrf<input type="hidden" name="status" value="{{ $next[0] }}"><button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">{{ $next[1] }}</button></form>@endif
        <a class="text-sm text-slate-600 hover:text-slate-900" href="{{ route('apoteker.queue.index') }}">← Kembali ke antrean</a>
    </div></div>
</x-app-layout>
