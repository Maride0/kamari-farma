@php
    $isDash = request()->routeIs('kasir.dashboard');
    $isPos = request()->routeIs('kasir.pos.*');
    $navBase = 'flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold transition-all';
    $navActive = 'bg-slate-900 text-white shadow-sm';
    $navIdle = 'text-slate-700 hover:bg-slate-50';
@endphp

<x-app-layout>
    <div class="min-h-screen bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-7xl">
            <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-col lg:flex-row">
                    <aside class="w-full shrink-0 border-b border-slate-100 bg-white p-6 lg:w-[280px] lg:border-b-0 lg:border-r">
                        <div class="flex items-center gap-3">
                            <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-slate-900 text-sm font-bold text-white">
                                KF
                            </div>
                            <div>
                                <p class="text-base font-bold text-slate-900">Kamari Farma</p>
                                <p class="text-xs font-medium text-slate-500">Farmaku</p>
                            </div>
                        </div>

                        <div class="mt-8">
                            <p class="text-xs font-bold uppercase tracking-wider text-slate-400">MENU</p>
                            <nav class="mt-4 space-y-1.5">
                                <a class="{{ $navBase }} {{ $isDash ? $navActive : $navIdle }}" href="{{ route('kasir.dashboard') }}">
                                    Dashboard
                                </a>
                                <a class="{{ $navBase }} {{ $isPos ? $navActive : $navIdle }}" href="{{ route('kasir.pos.index') }}">
                                    Transaksi (POS)
                                </a>
                                <span class="{{ $navBase }} pointer-events-none text-slate-400">Produk</span>
                                <span class="{{ $navBase }} pointer-events-none text-slate-400">Customer</span>
                                <span class="{{ $navBase }} pointer-events-none text-slate-400">User</span>
                            </nav>
                        </div>

                        <div class="mt-8">
                            <p class="text-xs font-bold uppercase tracking-wider text-slate-400">PREFERENCES</p>
                            <div class="mt-4 space-y-1.5">
                                <div class="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2.5">
                                    <span class="text-sm font-semibold text-slate-700">Dark Mode</span>
                                    <span class="rounded-full bg-slate-200 px-2 py-1 text-[10px] font-semibold text-slate-500">Off</span>
                                </div>
                                <span class="{{ $navBase }} pointer-events-none text-slate-500">Settings</span>
                                <span class="{{ $navBase }} pointer-events-none text-slate-500">Help</span>
                            </div>
                        </div>
                    </aside>

                    <main class="flex-1 p-6">
                        <header class="mb-6 flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <p class="text-sm font-medium text-slate-600">Welcome,</p>
                                <p class="text-lg font-bold text-slate-900">{{ auth()->user()->name ?? 'Kasir' }}</p>
                            </div>
                            <div class="flex flex-1 items-center justify-center">
                                <div class="relative w-full max-w-md">
                                    <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">🔍</span>
                                    <input
                                        type="text"
                                        placeholder="Search anything"
                                        class="w-full rounded-lg border border-slate-200 bg-slate-50 py-2.5 pl-10 pr-4 text-sm text-slate-700 placeholder-slate-400 focus:border-slate-300 focus:bg-white focus:outline-none focus:ring-2 focus:ring-slate-200"
                                    />
                                </div>
                            </div>
                            <div class="flex items-center gap-3">
                                <span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-1 text-xs text-slate-500">🔔</span>
                                <div class="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-1.5">
                                    <div class="flex h-8 w-8 items-center justify-center rounded-full bg-slate-900 text-xs font-bold text-white">
                                        {{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr(auth()->user()->name ?? 'K', 0, 1)) }}
                                    </div>
                                    <div class="text-left">
                                        <p class="text-xs font-bold text-slate-900">{{ auth()->user()->name ?? 'Kasir' }}</p>
                                        <p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">kasir</p>
                                    </div>
                                    <span class="text-slate-400">▾</span>
                                </div>
                            </div>
                        </header>

                        <section class="space-y-6">
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                    <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Total Customers</p>
                                    <p class="mt-2 text-3xl font-bold text-slate-900">7,986</p>
                                    <p class="mt-1 text-xs text-slate-500">+12% this month</p>
                                </div>
                                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                    <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Total Transaction</p>
                                    <p class="mt-2 text-3xl font-bold text-slate-900">5,120</p>
                                    <p class="mt-1 text-xs text-slate-500">+5% this week</p>
                                </div>
                                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                    <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Total Sales</p>
                                    <p class="mt-2 text-3xl font-bold text-slate-900">28,786</p>
                                    <p class="mt-1 text-xs text-slate-500">Last 30 days</p>
                                </div>
                                <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                    <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Total Income</p>
                                    <p class="mt-2 text-3xl font-bold text-slate-900">Rp 25 jt</p>
                                    <p class="mt-1 text-xs text-slate-500">Net revenue</p>
                                </div>
                            </div>

                            <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
                                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                                    <div class="mb-4 flex items-center justify-between">
                                        <div>
                                            <h3 class="text-base font-bold text-slate-900">Sales Performance</h3>
                                            <p class="mt-1 text-xs text-slate-500">Monthly sales overview</p>
                                        </div>
                                    </div>
                                    <div class="flex h-64 items-center justify-center rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 text-sm text-slate-400">
                                        Chart placeholder
                                    </div>
                                </div>

                                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                                    <div class="mb-4 flex items-center justify-between">
                                        <h3 class="text-base font-bold text-slate-900">Payment Methods</h3>
                                    </div>
                                    <div class="flex h-64 items-center justify-center rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 text-sm text-slate-400">
                                        Chart placeholder
                                    </div>
                                </div>
                            </div>

                            <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
                                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                                    <div class="mb-4 flex items-center justify-between">
                                        <div>
                                            <h3 class="text-base font-bold text-slate-900">Revenue Performance</h3>
                                            <p class="mt-1 text-xs text-slate-500">Monthly revenue</p>
                                        </div>
                                    </div>
                                    <div class="flex h-52 items-center justify-center rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 text-sm text-slate-400">
                                        Chart placeholder
                                    </div>
                                </div>

                                <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                                    <div class="mb-4 flex items-center justify-between">
                                        <h3 class="text-base font-bold text-slate-900">Top Transaction</h3>
                                        <span class="text-xs text-slate-500">Today</span>
                                    </div>
                                    <div class="space-y-3">
                                        @for ($i = 0; $i < 5; $i++)
                                            <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                                                <span>TRX00{{ $i + 1 }}</span>
                                                <span class="font-semibold text-slate-800">Rp 120.000</span>
                                            </div>
                                        @endfor
                                    </div>
                                </div>
                            </div>
                        </section>
                    </main>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
