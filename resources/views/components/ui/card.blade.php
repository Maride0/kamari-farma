@props([
    'class' => '',
    'padding' => 'p-5',
    'as' => 'div',
])

@php
    $classes = trim('rounded-2xl border border-slate-200 bg-white shadow-sm '.$padding.' '.$class);
@endphp

<{{ $as }} {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</{{ $as }}>
