<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Kasir Dashboard - Kamari Farma</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-gray-50 text-gray-900">
    <div class="min-h-screen">
        <div class="mx-auto max-w-[1600px] px-4 py-6">
            <div class="rounded-2xl border border-gray-200 bg-white shadow-lg">
                <div class="grid gap-6 p-6 lg:grid-cols-[280px_1fr]">
                    <!-- Left Sidebar -->
                    <aside class="relative z-50 rounded-2xl border border-gray-200 bg-gray-50 p-5">
                        <!-- Brand Section -->
                        <div class="flex items-center gap-3">
                            <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-600 text-lg font-bold text-white">
                                <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z" />
                                </svg>
                            </div>
                            <div>
                                <p class="text-sm font-bold text-gray-900">Kamari Farma</p>
                                <p class="text-xs text-gray-500">Farmaku</p>
                            </div>
                        </div>

                        <!-- Menu Section -->
                        <div class="mt-8">
                            <p class="text-xs font-bold uppercase tracking-wider text-gray-400">Menu</p>
                            <nav class="mt-3 space-y-1.5">
                                <a
                                    href="{{ route('kasir.dashboard') }}"
                                    class="flex items-center gap-3 rounded-lg bg-gray-900 px-3 py-2.5 text-sm font-semibold text-white transition-colors"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
                                    </svg>
                                    Dashboard
                                </a>
                                <span class="block px-3 pt-3 text-xs font-bold uppercase tracking-wider text-gray-400">
                                    Transaksi
                                </span>
                                <a
                                    href="{{ route('kasir.pos.index') }}"
                                    class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                    </svg>
                                    Kasir (POS)
                                </a>
                                <a
                                    href="{{ route('kasir.pendaftaran.index') }}"
                                    class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10m-12 9h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                                    </svg>
                                    Pendaftaran
                                </a>
                                <a
                                    href="{{ route('kasir.riwayat.index') }}"
                                    class="{{ request()->routeIs('kasir.riwayat.*') ? 'flex items-center gap-3 rounded-lg bg-gray-900 px-3 py-2.5 text-sm font-semibold text-white transition-colors' : 'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white' }}"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7h18M3 12h18M3 17h18" />
                                    </svg>
                                    Riwayat Kasir
                                </a>
                                <span class="flex cursor-not-allowed items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-400">
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />
                                    </svg>
                                    Penebusan Resep
                                </span>
                                <span class="block px-3 pt-3 text-xs font-bold uppercase tracking-wider text-gray-400">
                                    Master
                                </span>
                                <a
                                    href="{{ route('kasir.items.index') }}"
                                    class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                                    </svg>
                                    Items
                                </a>
                                @if (Route::has('kasir.coa.index'))
                                    <a
                                        href="{{ route('kasir.coa.index') }}"
                                        class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white"
                                    >
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16" />
                                        </svg>
                                        Master COA
                                    </a>
                                @endif
                                <a
                                    href="{{ route('kasir.pasien.index') }}"
                                    class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                                    </svg>
                                    Pasien
                                </a>
                                <span class="block px-3 pt-3 text-xs font-bold uppercase tracking-wider text-gray-400">
                                    Laporan
                                </span>
                                <a
                                    href="{{ route('kasir.laporan.penjualan') }}"
                                    class="{{ request()->routeIs('kasir.laporan.penjualan') ? 'flex items-center gap-3 rounded-lg bg-gray-900 px-3 py-2.5 text-sm font-semibold text-white transition-colors' : 'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white' }}"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                    </svg>
                                    Laporan Penjualan
                                </a>
                                <a
                                    href="{{ route('kasir.laporan.jasa-dokter') }}"
                                    class="{{ request()->routeIs('kasir.laporan.jasa-dokter*') ? 'flex items-center gap-3 rounded-lg bg-gray-900 px-3 py-2.5 text-sm font-semibold text-white transition-colors' : 'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white' }}"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    Laporan Jasa Dokter
                                </a>
                                <span class="flex cursor-not-allowed items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-400">
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10m-12 9h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                                    </svg>
                                    Laporan Shift
                                </span>
                                <a
                                    href="{{ route('kasir.laporan.jurnal-umum') }}"
                                    class="{{ request()->routeIs('kasir.laporan.jurnal-umum*') ? 'flex items-center gap-3 rounded-lg bg-gray-900 px-3 py-2.5 text-sm font-semibold text-white transition-colors' : 'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white' }}"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                    </svg>
                                    Jurnal Umum
                                </a>
                                <a
                                    href="{{ route('kasir.laporan.buku-besar') }}"
                                    class="{{ request()->routeIs('kasir.laporan.buku-besar*') ? 'flex items-center gap-3 rounded-lg bg-gray-900 px-3 py-2.5 text-sm font-semibold text-white transition-colors' : 'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-600 transition-colors hover:bg-white' }}"
                                >
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                                    </svg>
                                    Buku Besar
                                </a>
                            </nav>
                        </div>

                        <!-- Preferences Section -->
                        <div class="mt-8">
                            <p class="text-xs font-bold uppercase tracking-wider text-gray-400">Preferences</p>
                            <div class="mt-3 space-y-1.5">
                                <div class="flex items-center justify-between rounded-lg bg-white px-3 py-2.5">
                                    <div class="flex items-center gap-3">
                                        <svg class="h-5 w-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
                                        </svg>
                                        <span class="text-sm font-semibold text-gray-600">Dark Mode</span>
                                    </div>
                                    <span class="rounded-full bg-gray-200 px-2.5 py-1 text-[10px] font-semibold text-gray-600">Off</span>
                                </div>
                                <span class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-500">
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                    </svg>
                                    Settings
                                </span>
                                <span class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-gray-500">
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    Help
                                </span>
                            </div>
                        </div>
                    </aside>

                    <!-- Main Content Area -->
                    <section class="space-y-6">
                        <!-- Topbar -->
                        <div class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-gray-200 bg-white px-6 py-4 shadow-sm">
                            <div>
                                <p class="text-sm text-gray-500">Welcome,</p>
                                <p class="text-lg font-bold text-gray-900">{{ auth()->user()->name ?? 'Kasir' }}</p>
                            </div>
                            <div class="flex flex-1 items-center justify-center px-4">
                                <div class="relative w-full max-w-md">
                                    <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                    </svg>
                                    <input
                                        type="text"
                                        placeholder="Search anything"
                                        class="w-full rounded-lg border border-gray-200 bg-gray-50 py-2.5 pl-10 pr-4 text-sm text-gray-600 placeholder-gray-400 focus:border-gray-300 focus:outline-none focus:ring-2 focus:ring-gray-200"
                                    />
                                </div>
                            </div>
                            <div class="flex items-center gap-3">
                                <button class="rounded-full border border-gray-200 bg-gray-50 p-2 text-gray-500 transition-colors hover:bg-gray-100">
                                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                                    </svg>
                                </button>
                                <div class="flex items-center gap-2 rounded-full border border-gray-200 bg-white px-3 py-1.5">
                                    <div class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-600 text-xs font-bold text-white">
                                        {{ strtoupper(substr(auth()->user()->name ?? 'K', 0, 1)) }}
                                    </div>
                                    <span class="text-xs font-semibold text-gray-700">{{ auth()->user()->name ?? 'Kasir' }}</span>
                                    <svg class="h-4 w-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                    </svg>
                                </div>
                            </div>
                        </div>

                        <!-- KPI Cards -->
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <p class="text-xs font-bold uppercase tracking-wider text-gray-400">Total Pasien</p>
                                        <p class="mt-2 text-3xl font-bold text-gray-900">{{ number_format($kpi_total_pasien_hari_ini, 0, ',', '.') }}</p>
                                        <p class="mt-1 text-xs text-gray-500">Hari ini</p>
                                    </div>
                                    <div class="rounded-lg bg-teal-100 p-3">
                                        <svg class="h-6 w-6 text-teal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />
                                        </svg>
                                    </div>
                                </div>
                            </div>
                            <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <p class="text-xs font-bold uppercase tracking-wider text-gray-400">Total Transaksi</p>
                                        <p class="mt-2 text-3xl font-bold text-gray-900">{{ number_format($kpi_total_transaksi_hari_ini, 0, ',', '.') }}</p>
                                        <p class="mt-1 text-xs text-gray-500">Hari ini</p>
                                    </div>
                                    <div class="rounded-lg bg-blue-100 p-3">
                                        <svg class="h-6 w-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                    </div>
                                </div>
                            </div>
                            <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <p class="text-xs font-bold uppercase tracking-wider text-gray-400">Total Pendapatan</p>
                                        <p class="mt-2 text-3xl font-bold text-gray-900">{{ $kpi_total_pendapatan_hari_ini }}</p>
                                        <p class="mt-1 text-xs text-gray-500">Net (paid)</p>
                                    </div>
                                    <div class="rounded-lg bg-yellow-100 p-3">
                                        <svg class="h-6 w-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                                        </svg>
                                    </div>
                                </div>
                            </div>
                            <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <p class="text-xs font-bold uppercase tracking-wider text-gray-400">Piutang (Belum Lunas)</p>
                                        <p class="mt-2 text-3xl font-bold text-gray-900">{{ $kpi_piutang_outstanding }}</p>
                                        <p class="mt-1 text-xs text-gray-500">Outstanding</p>
                                    </div>
                                    <div class="rounded-lg bg-green-100 p-3">
                                        <svg class="h-6 w-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Charts Row 1 -->
                        <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
                            <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <h3 class="text-sm font-bold text-gray-900">Sales Performance</h3>
                                        <p class="mt-1 text-xs text-gray-500">See how your sales grow month by month in 2024 and 2025</p>
                                    </div>
                                    <div class="flex gap-2">
                                        <select class="rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-600 focus:outline-none">
                                            <option>2024</option>
                                            <option>2025</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="mt-6 flex h-64 items-center justify-center rounded-xl border-2 border-dashed border-gray-200 bg-gray-50">
                                    <div class="text-center">
                                        <p class="text-sm font-semibold text-gray-400">Line Chart Placeholder</p>
                                        <p class="mt-1 text-xs text-gray-400">Sales Performance Visualization</p>
                                    </div>
                                </div>
                            </div>
                            <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <h3 class="text-sm font-bold text-gray-900">Payment Methods</h3>
                                    <span class="text-xs text-gray-500">Summary</span>
                                </div>
                                <div class="mt-6 flex h-40 items-center justify-center">
                                    <div class="relative">
                                        <div class="flex h-32 w-32 items-center justify-center rounded-full border-4 border-dashed border-gray-200 bg-gray-50">
                                            <span class="text-2xl font-bold text-gray-400">5,120</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="mt-6 space-y-2.5">
                                    <div class="flex items-center justify-between text-xs">
                                        <div class="flex items-center gap-2">
                                            <div class="h-3 w-3 rounded-full bg-indigo-600"></div>
                                            <span class="text-gray-600">E-Wallet</span>
                                        </div>
                                        <span class="font-bold text-gray-900">36%</span>
                                    </div>
                                    <div class="flex items-center justify-between text-xs">
                                        <div class="flex items-center gap-2">
                                            <div class="h-3 w-3 rounded-full bg-blue-500"></div>
                                            <span class="text-gray-600">Debit Card</span>
                                        </div>
                                        <span class="font-bold text-gray-900">22%</span>
                                    </div>
                                    <div class="flex items-center justify-between text-xs">
                                        <div class="flex items-center gap-2">
                                            <div class="h-3 w-3 rounded-full bg-cyan-400"></div>
                                            <span class="text-gray-600">Cash</span>
                                        </div>
                                        <span class="font-bold text-gray-900">24%</span>
                                    </div>
                                    <div class="flex items-center justify-between text-xs">
                                        <div class="flex items-center gap-2">
                                            <div class="h-3 w-3 rounded-full bg-purple-500"></div>
                                            <span class="text-gray-600">QRIS</span>
                                        </div>
                                        <span class="font-bold text-gray-900">19%</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Charts Row 2 -->
                        <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
                            <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <h3 class="text-sm font-bold text-gray-900">Revenue Performance</h3>
                                        <div class="mt-1 flex items-center gap-3 text-xs text-gray-500">
                                            <div class="flex items-center gap-1.5">
                                                <div class="h-2 w-2 rounded-full bg-gray-400"></div>
                                                <span>Target Revenue</span>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <div class="h-2 w-2 rounded-full bg-blue-500"></div>
                                                <span>Actual Revenue</span>
                                            </div>
                                        </div>
                                    </div>
                                    <select class="rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-600 focus:outline-none">
                                        <option>Weekly</option>
                                        <option>Monthly</option>
                                    </select>
                                </div>
                                <div class="mt-6 flex h-48 items-center justify-center rounded-xl border-2 border-dashed border-gray-200 bg-gray-50">
                                    <div class="text-center">
                                        <p class="text-sm font-semibold text-gray-400">Bar Chart Placeholder</p>
                                        <p class="mt-1 text-xs text-gray-400">Revenue Performance Visualization</p>
                                    </div>
                                </div>
                            </div>
                            <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <h3 class="text-sm font-bold text-gray-900">Top Transaction</h3>
                                        <p class="mt-1 text-xs text-gray-500">Highlights of the highest transactions made this week</p>
                                    </div>
                                    <a href="#" class="text-xs font-semibold text-indigo-600 hover:text-indigo-700">See All</a>
                                </div>
                                <div class="mt-6 space-y-3">
                                    @for ($i = 0; $i < 5; $i++)
                                        <div class="flex items-center justify-between rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                                            <div>
                                                <p class="text-xs font-semibold text-gray-900">#TRX{{ str_pad($i + 1, 3, '0', STR_PAD_LEFT) }}</p>
                                                <p class="mt-0.5 text-xs text-gray-500">#C{{ 390 + $i }} • {{ now()->subDays($i)->format('d-m-Y') }}</p>
                                            </div>
                                            <div class="text-right">
                                                <p class="text-xs font-bold text-gray-900">${{ number_format(150 + ($i * 25), 0, '.', ',') }}</p>
                                                <p class="mt-0.5 text-xs text-gray-500">{{ 10 + $i }} items</p>
                                            </div>
                                        </div>
                                    @endfor
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
