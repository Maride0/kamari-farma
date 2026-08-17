<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ?? 'Admin' }} - Kamari Farma</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased">
        <x-layouts.app-shell :title="isset($header) ? trim(strip_tags($header)) : ($title ?? 'Admin')">
            @isset($header)
                <div class="mb-6 rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
                    {{ $header }}
                </div>
            @endisset

            {{ $slot }}
        </x-layouts.app-shell>
    </body>
</html>
