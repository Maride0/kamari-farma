@props([
    'class' => '',
])

<div {{ $attributes->merge(['class' => 'rounded-2xl border border-slate-200 bg-white p-5 shadow-sm '.$class]) }}>
    {{ $slot }}
</div>
