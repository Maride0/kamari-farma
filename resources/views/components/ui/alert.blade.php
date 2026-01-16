@props([
    'type' => 'info',
    'title' => null,
])

@php
    $variants = [
        'success' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
        'error' => 'border-rose-200 bg-rose-50 text-rose-700',
        'warning' => 'border-amber-200 bg-amber-50 text-amber-800',
        'info' => 'border-blue-200 bg-blue-50 text-blue-800',
    ];
@endphp

<div {{ $attributes->merge(['class' => 'rounded-lg border px-4 py-3 text-sm '.($variants[$type] ?? $variants['info'])]) }}>
    @if ($title)
        <div class="mb-1 font-semibold">{{ $title }}</div>
    @endif
    {{ $slot }}
</div>
