@props([
    'class' => '',
])

<div {{ $attributes->merge(['class' => 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm '.$class]) }}>
    <table class="min-w-full divide-y divide-slate-200 text-sm">
        @isset($head)
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">
                {{ $head }}
            </thead>
        @endisset
        <tbody class="divide-y divide-slate-100">
            {{ $slot }}
        </tbody>
    </table>
</div>
