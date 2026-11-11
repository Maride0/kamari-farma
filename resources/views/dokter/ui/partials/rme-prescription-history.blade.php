@php($snapshot = \App\View\RmePrescriptionSnapshot::forRecord($history))
<div class="min-w-0 border-t border-slate-100 pt-3 sm:col-span-2" data-rme-prescription-history>
    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">e-Resep Kunjungan Ini</p>
    @if (! $snapshot)
        <p class="mt-2 text-sm text-slate-500">Tidak ada e-Resep final pada kunjungan ini.</p>
    @else
        <p class="mt-1 break-all text-xs text-slate-500">{{ $snapshot['id'] }}</p>
        @if ($snapshot['items'])
            <ul class="mt-2 divide-y divide-slate-100" aria-label="Obat yang diresepkan">
                @foreach ($snapshot['items'] as $item)
                    <li class="min-w-0 py-2" data-history-medicine="{{ $item['id'] }}">
                        <div class="flex flex-wrap justify-between gap-x-3 gap-y-1">
                            <span class="min-w-0 break-words font-medium text-slate-800">{{ $item['name'] }}</span>
                            <span class="text-slate-700">{{ $item['quantity'] }} {{ $item['unit'] }}</span>
                        </div>
                        <p class="mt-1 break-words text-xs text-slate-600">Dosis: {{ $item['dose'] }} · Aturan pakai: {{ $item['usage'] }}</p>
                        @if ($item['notes'])
                            <details class="mt-1 text-xs text-slate-600"><summary class="cursor-pointer">Catatan obat</summary><p class="mt-1 whitespace-pre-line break-words">{{ $item['notes'] }}</p></details>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @foreach ($snapshot['racikans'] as $group)
            <div class="mt-2 min-w-0 rounded-lg border border-slate-100 bg-slate-50 p-3" data-history-racikan="{{ $group['id'] }}">
                <div class="flex flex-wrap justify-between gap-x-3 gap-y-1">
                    <span class="min-w-0 break-words font-medium text-slate-800">{{ $group['name'] }}</span>
                    <span class="text-slate-700">{{ $group['quantity'] }} {{ $group['unit'] }}</span>
                </div>
                <p class="mt-1 break-words text-xs text-slate-600">Aturan pakai: {{ $group['usage'] }}</p>
                <details class="mt-2 text-xs text-slate-600">
                    <summary class="cursor-pointer">Komposisi per {{ $group['unit'] }} ({{ count($group['ingredients']) }} bahan)</summary>
                    <ul class="mt-2 space-y-2">
                        @forelse ($group['ingredients'] as $ingredient)
                            <li class="break-words" data-history-ingredient="{{ $ingredient['id'] }}">
                                <span class="font-medium">{{ $ingredient['name'] }}</span>
                                @if ($ingredient['structured'])
                                    <p>Dosis: {{ $ingredient['dose'] }} per {{ $group['unit'] }}</p>
                                    <p>Kekuatan tersimpan: {{ $ingredient['strength'] }}</p>
                                    <p>Setara tersimpan: {{ $ingredient['quantity'] }} {{ $ingredient['unit'] }} per {{ $group['unit'] }}</p>
                                @else
                                    <p>{{ $ingredient['quantity'] }} {{ $ingredient['unit'] }} per {{ $group['unit'] }} · Dosis/catatan bahan: {{ $ingredient['dose'] }}</p>
                                @endif
                                @if ($ingredient['dose_note'])<p class="whitespace-pre-line">Catatan bahan: {{ $ingredient['dose_note'] }}</p>@endif
                                @if ($ingredient['notes'])<p class="whitespace-pre-line">{{ $ingredient['notes'] }}</p>@endif
                            </li>
                        @empty
                            <li>Bahan racikan tidak tercatat.</li>
                        @endforelse
                    </ul>
                </details>
                @if ($group['notes'])
                    <details class="mt-1 text-xs text-slate-600"><summary class="cursor-pointer">Catatan racikan</summary><p class="mt-1 whitespace-pre-line break-words">{{ $group['notes'] }}</p></details>
                @endif
            </div>
        @endforeach
        @if (! $snapshot['items'] && ! $snapshot['racikans'])
            <p class="mt-2 text-sm text-slate-500">Rincian obat tidak tercatat.</p>
        @endif
        @if ($snapshot['notes'])
            <details class="mt-2 text-xs text-slate-600"><summary class="cursor-pointer">Catatan resep</summary><p class="mt-1 whitespace-pre-line break-words">{{ $snapshot['notes'] }}</p></details>
        @endif
    @endif
</div>
