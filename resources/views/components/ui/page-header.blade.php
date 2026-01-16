@props([
    'title' => null,
    'subtitle' => null,
])

@php
    $titleSlot = $title instanceof \Illuminate\View\ComponentSlot ? $title : null;
    $subtitleSlot = $subtitle instanceof \Illuminate\View\ComponentSlot ? $subtitle : null;
    $titleText = $titleSlot ? $titleSlot : $title;
    $subtitleText = $subtitleSlot ? $subtitleSlot : $subtitle;
@endphp

<div class="mb-6 flex flex-wrap items-center justify-between gap-4">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $titleText }}</h1>
        @if ($subtitleText)
            <p class="mt-1 text-sm text-slate-500">{{ $subtitleText }}</p>
        @endif
    </div>
    @if (isset($actions))
        <div class="flex flex-wrap items-center gap-2">
            {{ $actions }}
        </div>
    @endif
</div>
