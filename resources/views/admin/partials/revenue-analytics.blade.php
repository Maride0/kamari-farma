@php
    $categories = $revenue['categories'];
    $maximum = max([1, ...array_map(fn ($category) => abs($category['amount']), $categories)]);
@endphp

<x-ui.card class="min-w-0">
    <h2 class="text-base font-semibold text-slate-900">Komposisi Pendapatan</h2>
    <p class="mt-1 text-xs text-slate-500">
        7 hari terakhir
        @if ($revenue['adjustment'] !== 0)
            · Sebelum potongan
        @endif
    </p>
    @if ($categories)
        <ol class="mt-4 space-y-3" aria-label="Komposisi pendapatan apotek">
            @foreach ($categories as $category)
                <li data-revenue-category="{{ $category['key'] }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                        <span class="font-medium text-slate-700">{{ $category['name'] }}</span>
                        <span class="font-semibold {{ $category['amount'] < 0 ? 'text-rose-700' : 'text-slate-900' }}">Rp {{ number_format($category['amount'], 0, ',', '.') }}</span>
                    </div>
                    <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                        <div class="h-full rounded-full" style="width: {{ number_format(abs($category['amount']) / $maximum * 100, 2, '.', '') }}%; background-color: {{ $category['amount'] < 0 ? '#be123c' : $category['color'] }}"></div>
                    </div>
                </li>
            @endforeach
        </ol>
    @else
        <p class="mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-500" data-revenue-empty>Belum ada pendapatan dalam 7 hari terakhir.</p>
    @endif
    @if ($revenue['adjustment'] !== 0)
        <dl class="mt-4 border-t border-slate-100 pt-3 text-sm">
            <div class="flex flex-wrap justify-between gap-2"><dt>{{ $revenue['adjustment'] < 0 ? 'Potongan' : 'Penyesuaian' }}</dt><dd class="font-medium">{{ $revenue['adjustment'] < 0 ? '−' : '+' }} Rp {{ number_format(abs($revenue['adjustment']), 0, ',', '.') }}</dd></div>
        </dl>
    @endif
    <div class="mt-4 flex flex-wrap justify-between gap-2 border-t border-slate-200 pt-3 text-sm font-semibold text-slate-900">
        <span>Total Pendapatan</span><span>Rp {{ number_format($revenue['total'], 0, ',', '.') }}</span>
    </div>
</x-ui.card>
