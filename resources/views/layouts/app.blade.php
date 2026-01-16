<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Laravel') }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased">
        <x-layouts.app-shell :title="isset($header) ? trim(strip_tags($header)) : null">
            @isset($header)
                <div class="mb-6 rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
                    {{ $header }}
                </div>
            @endisset

            {{ $slot }}
        </x-layouts.app-shell>
        <script>
            (function () {
                const root = document.documentElement;
                const key = 'ui.sidebar.collapsed';
                const isCollapsed = localStorage.getItem(key) === 'true';
                if (isCollapsed) {
                    root.classList.add('sidebar-collapsed');
                }

                if (!window.toggleSidebar) {
                    window.toggleSidebar = function toggleSidebar() {
                        const next = !root.classList.contains('sidebar-collapsed');
                        root.classList.toggle('sidebar-collapsed', next);
                        localStorage.setItem(key, next ? 'true' : 'false');
                    };
                }
            })();
        </script>
    </body>
</html>
