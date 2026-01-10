<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>Dokter Dashboard</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-slate-50 text-slate-900">
        <div class="min-h-screen lg:flex">
            <aside class="w-full border-b border-slate-200 bg-white lg:w-64 lg:border-b-0 lg:border-r">
                <div class="flex h-full flex-col px-4 py-6">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                        <div class="flex items-center gap-3">
                            <div class="flex h-10 w-10 items-center justify-center rounded-full bg-slate-900 text-sm font-semibold text-white">
                                {{ Str::upper(Str::substr(auth()->user()->name ?? 'D', 0, 1)) }}
                            </div>
                            <div>
                                <p class="text-sm font-semibold text-slate-900">{{ auth()->user()->name ?? '-' }}</p>
                                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">DOKTER</p>
                            </div>
                        </div>
                    </div>

                    <div class="mt-6">
                        <p class="px-2 text-xs font-semibold uppercase tracking-wider text-slate-400">Main</p>
                        <nav class="mt-2 space-y-1">
                            @php
                                $navItem = function ($active) {
                                    return $active
                                        ? 'flex items-center gap-2 rounded-lg bg-blue-50 px-3 py-2 text-sm font-semibold text-blue-700 shadow-sm ring-1 ring-blue-100 before:mr-2 before:h-5 before:w-1 before:rounded-full before:bg-blue-600'
                                        : 'flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50 hover:text-slate-900';
                                };
                            @endphp
                            <a class="{{ $navItem(request()->routeIs('dokter.ui.dashboard')) }}" href="{{ route('dokter.ui.dashboard') }}">
                                Dashboard
                            </a>
                            <a class="{{ $navItem(request()->routeIs('dokter.ui.antrian.index')) }}" href="{{ route('dokter.ui.antrian.index') }}">
                                Antrian
                            </a>
                        </nav>
                    </div>

                    <div class="mt-6">
                        <p class="px-2 text-xs font-semibold uppercase tracking-wider text-slate-400">Clinical</p>
                        <nav class="mt-2 space-y-1">
                            <a class="{{ $navItem(request()->routeIs('dokter.ui.pasien.*')) }}" href="{{ route('dokter.ui.pasien.index') }}">
                                Pasien
                            </a>
                            <a class="{{ $navItem(request()->routeIs('dokter.ui.rme.*')) }}" href="{{ route('dokter.ui.rme.index') }}">
                                Rekam Medis
                            </a>
                            <a class="{{ $navItem(request()->routeIs('dokter.ui.eresep.*')) }}" href="{{ route('dokter.ui.eresep.index') }}">
                                e-Resep
                            </a>
                        </nav>
                    </div>

                    <div class="mt-auto pt-6">
                        <div class="mb-4 border-t border-slate-200 pt-4"></div>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button
                                type="submit"
                                class="flex w-full items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50 hover:text-slate-900"
                            >
                                Logout
                            </button>
                        </form>
                    </div>
                </div>
            </aside>

            <main class="flex-1 px-4 py-6 lg:px-8">
                @if (session('success'))
                    <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        {{ session('success') }}
                    </div>
                @endif

                @if (session('error'))
                    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                        {{ session('error') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                        <ul class="list-disc space-y-1 pl-5">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @yield('content')
            </main>
        </div>
    </body>
</html>
