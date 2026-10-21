<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Detail Antrean Obat</h2></x-slot>
    <div class="py-6"><div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        @if (session('status')) <div class="rounded-lg bg-green-50 p-3 text-sm text-green-700">{{ session('status') }}</div> @endif
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200"><div class="flex flex-wrap items-start justify-between gap-4"><div><p class="text-sm text-slate-500">Nomor antrean</p><p class="text-3xl font-bold text-blue-700">{{ str_pad($queue->queue_number, 3, '0', STR_PAD_LEFT) }}</p><p class="text-sm text-slate-500">{{ $queue->queue_date?->format('d M Y') }} · {{ $queue->queued_at?->format('H:i') }}</p></div><div class="text-right"><p class="font-semibold">{{ $queue->transaksi?->pasien?->nama_pasien ?? '-' }}</p><p class="text-sm text-slate-600">Dr. {{ $queue->transaksi?->dokter?->nama_dokter ?? '-' }}</p><p class="mt-1 font-semibold">{{ \App\Http\Controllers\Apoteker\PharmacyQueueController::label($queue->status) }}</p></div></div></div>
        @if ($hasInvalidDetails)<div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Data obat yang harus disiapkan tidak dapat ditemukan atau tidak sesuai dengan resep transaksi.</div>@endif
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200"><h3 class="text-lg font-semibold">Yang Disiapkan</h3><p class="mb-3 text-sm text-slate-500">Jumlah dan satuan mengikuti barang yang benar-benar dibeli.</p><div class="divide-y divide-slate-100">
            <h4 class="font-medium">Obat Resep Non-Racikan</h4>
            @forelse ($details as $detail)
                <div class="flex flex-wrap justify-between gap-2 py-3"><div><p class="font-medium">{{ $detail->nama_item_snapshot ?? $detail->item?->nama_item ?? '-' }}</p><p class="text-sm text-slate-500">{{ $detail->qty }} {{ $detail->satuan_snapshot ?? '' }}</p></div><div class="text-right text-sm text-slate-600"><p>Instruksi Resep</p><p>{{ $detail->eResepItem?->dosis ?: '—' }}{{ $detail->eResepItem?->aturan_pakai ? ' · '.$detail->eResepItem->aturan_pakai : '' }}</p>@if ($detail->eResepItem?->catatan_item)<p>{{ $detail->eResepItem->catatan_item }}</p>@endif</div></div>
            @empty <p class="py-4 text-sm text-slate-500">Tidak ada detail obat resep yang dapat ditampilkan.</p> @endforelse
        </div></div>
        @foreach ($racikanGroups as $groupId => $ingredients)
            @php
                $racikan = $ingredients->first()->racikanIngredient->racikan;
                $state = $queue->transaksi->racikanPosGroups->firstWhere('e_resep_racikan_id', $groupId);
                $packaging = $queue->transaksi->detailTransaksis->where('racikan_component_type', 'packaging')->where('e_resep_racikan_id', $groupId);
            @endphp
            <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
                <h3 class="text-lg font-semibold">Racikan: {{ $racikan->nama_racikan }}</h3>
                <p class="text-sm">Hasil: {{ \App\View\RacikanPresentation::number($racikan->qty_hasil) }} {{ $racikan->satuan_hasil_snapshot }}</p>
                <p class="text-sm">Aturan pakai: {{ $racikan->aturan_pakai ?: '—' }}</p>
                @if ($racikan->catatan)<p class="text-sm">Catatan: {{ $racikan->catatan }}</p>@endif
                @foreach ($ingredients as $detail)
                    @php $ingredient = $detail->racikanIngredient; @endphp
                    <div class="border-t border-slate-100 py-3 mt-2">
                        <p class="font-medium">{{ $ingredient->nama_item_snapshot ?: $detail->nama_item_snapshot }}</p>
                        @php $clinical = \App\View\RacikanPresentation::structured($ingredient); @endphp
                        @if ($clinical)
                            <dl class="mt-1 grid gap-x-4 gap-y-1 text-sm sm:grid-cols-2 break-words">
                                <div><dt class="text-slate-500">Dosis Diresepkan</dt><dd>{{ $clinical['dose'] }} × {{ $clinical['output'] }} {{ $clinical['output_unit'] }}</dd></div>
                                <div><dt class="text-slate-500">Kekuatan Obat</dt><dd>{{ $clinical['strength'] }}</dd></div>
                                <div><dt class="text-slate-500">Setara</dt><dd>{{ $clinical['equivalent'] }} per {{ $clinical['output_unit'] }}</dd></div>
                                <div><dt class="text-slate-500">Kebutuhan Fisik</dt><dd>{{ $clinical['batch'] }} untuk {{ $clinical['output'] }} {{ $clinical['output_unit'] }}</dd></div>
                                <div><dt class="text-slate-500">Disiapkan / Ditagihkan</dt><dd class="font-medium">{{ \App\View\RacikanPresentation::number($detail->qty) }} {{ $detail->satuan_snapshot }}</dd></div>
                            </dl>
                        @else
                        <p class="text-sm">Komposisi per {{ $racikan->satuan_hasil_snapshot ?: 'unit hasil' }}: {{ \App\View\RacikanPresentation::number($ingredient->qty) }} {{ $ingredient->satuan_snapshot }}</p>
                        @if ($clinicalTotals[$detail->id_detail] !== null)<p class="text-sm">Total kebutuhan klinis: {{ \App\View\RacikanPresentation::number($clinicalTotals[$detail->id_detail]) }} {{ $ingredient->satuan_snapshot }}</p>@endif
                        <p class="text-sm font-medium">Jumlah dibeli/disiapkan: {{ $detail->qty }} {{ $detail->satuan_snapshot }}</p>
                        @if ($detail->billing_resolution === 'manual')<p class="text-xs text-slate-500">Resolusi penjualan: manual</p>@endif

                        @endif
                        @if (filled($ingredient->dosis))<p class="text-sm">Catatan Bahan: {{ $ingredient->dosis }}</p>@endif
                        @if ($ingredient->catatan_item)<p class="text-sm">Catatan: {{ $ingredient->catatan_item }}</p>@endif
                    </div>
                @endforeach
                @if ($packaging->isNotEmpty())
                    <h4 class="font-medium">Kemasan (bahan non-obat)</h4>
                    @foreach ($packaging as $detail)<p class="text-sm">{{ $detail->nama_item_snapshot }} — {{ $detail->qty }} {{ $detail->satuan_snapshot }}</p>@endforeach
                @elseif ($state && $state->packaging_required === false)
                    <p class="text-sm text-slate-500">Bahan kemasan tambahan: tidak diperlukan</p>
                @endif
            </section>
        @endforeach
        @if ($racikanGroups->isNotEmpty() && $queue->transaksi->detailTransaksis->contains('racikan_component_type', 'fee'))
            <p class="text-sm text-slate-500">Jasa racik tercatat</p>
        @endif
        @foreach ($unavailableDetails as $detail)
            <div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
                Konteks resep tidak tersedia atau tidak sesuai. Pembelian tercatat: {{ $detail->nama_item_snapshot }} — {{ $detail->qty }} {{ $detail->satuan_snapshot }}.
            </div>
        @endforeach
        @php $next = match ($queue->status) { 'waiting' => ['preparing', 'Mulai Siapkan'], 'preparing' => ['ready', 'Tandai Siap Diambil'], 'ready' => ['completed', 'Tandai Sudah Diserahkan'], default => null }; @endphp
        @if ($next && $canAdvance)<form method="POST" action="{{ route('apoteker.queue.transition', $queue) }}" class="flex justify-end">@csrf<input type="hidden" name="status" value="{{ $next[0] }}"><button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">{{ $next[1] }}</button></form>@endif
        <a class="text-sm text-slate-600 hover:text-slate-900" href="{{ route('apoteker.queue.index') }}">← Kembali ke antrean</a>
    </div></div>
</x-app-layout>
