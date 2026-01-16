@php
    $user = auth()->user();
    $role = $user->role ?? 'user';

    $nav = [
        'dokter' => [
            'Main' => [
                ['label' => 'Dashboard', 'route' => 'dokter.ui.dashboard', 'active' => 'dokter.ui.dashboard', 'icon' => 'home'],
                ['label' => 'Antrian', 'route' => 'dokter.ui.antrian.index', 'active' => 'dokter.ui.antrian.index', 'icon' => 'queue'],
            ],
            'Clinical' => [
                ['label' => 'Pasien', 'route' => 'dokter.ui.pasien.index', 'active' => 'dokter.ui.pasien.*', 'icon' => 'user'],
                ['label' => 'Rekam Medis', 'route' => 'dokter.ui.rme.index', 'active' => 'dokter.ui.rme.*', 'icon' => 'file'],
                ['label' => 'e-Resep', 'route' => 'dokter.ui.eresep.index', 'active' => 'dokter.ui.eresep.*', 'icon' => 'pill'],
            ],
        ],
        'kasir' => [
            'Utama' => [
                ['label' => 'Dashboard', 'route' => 'kasir.dashboard', 'active' => 'kasir.dashboard', 'icon' => 'home'],
                ['label' => 'POS', 'route' => 'kasir.pos.index', 'active' => 'kasir.pos.*', 'icon' => 'cart'],
                ['label' => 'Riwayat', 'route' => 'kasir.riwayat.index', 'active' => 'kasir.riwayat.*', 'icon' => 'history'],
            ],
            'Master' => [
                ['label' => 'Pendaftaran', 'route' => 'kasir.pendaftaran.index', 'active' => 'kasir.pendaftaran.*', 'icon' => 'clipboard'],
                ['label' => 'Pasien', 'route' => 'kasir.pasien.index', 'active' => 'kasir.pasien.*', 'icon' => 'user'],
                ['label' => 'Items', 'route' => 'kasir.items.index', 'active' => 'kasir.items.*', 'icon' => 'box'],
                ['label' => 'COA', 'route' => 'kasir.coa.index', 'active' => 'kasir.coa.*', 'icon' => 'book'],
            ],
            'Laporan' => [
                ['label' => 'Jurnal Umum', 'route' => 'kasir.laporan.jurnal-umum', 'active' => 'kasir.laporan.jurnal-umum', 'icon' => 'ledger'],
                ['label' => 'Buku Besar', 'route' => 'kasir.laporan.buku-besar', 'active' => 'kasir.laporan.buku-besar', 'icon' => 'ledger'],
                ['label' => 'Penjualan', 'route' => 'kasir.laporan.penjualan', 'active' => 'kasir.laporan.penjualan', 'icon' => 'chart'],
                ['label' => 'Jasa Dokter', 'route' => 'kasir.laporan.jasa-dokter', 'active' => 'kasir.laporan.jasa-dokter', 'icon' => 'chart'],
            ],
        ],
        'admin' => [
            'Utama' => [
                ['label' => 'Dashboard', 'route' => 'admin.dashboard', 'active' => 'admin.dashboard', 'icon' => 'home'],
            ],
        ],
    ];

    $sections = $nav[$role] ?? [];

    $icon = function (string $name) {
        return match ($name) {
            'home' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10l9-7 9 7v10a1 1 0 0 1-1 1h-5a1 1 0 0 1-1-1V14H10v6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/></svg>',
            'queue' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h10"/></svg>',
            'user' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 21a8 8 0 1 0-16 0"/><circle cx="12" cy="7" r="4"/></svg>',
            'file' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M7 3h7l5 5v13a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/></svg>',
            'pill' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 16l8-8a4 4 0 0 0-6-6l-8 8a4 4 0 0 0 6 6z"/></svg>',
            'cart' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 6h15l-2 10H7L5 4H2"/><circle cx="9" cy="20" r="1"/><circle cx="18" cy="20" r="1"/></svg>',
            'history' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 2"/><path stroke-linecap="round" stroke-linejoin="round" d="M3 12a9 9 0 1 0 3-6.7"/></svg>',
            'clipboard' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 4h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><path stroke-linecap="round" stroke-linejoin="round" d="M9 4a2 2 0 1 0 6 0"/></svg>',
            'box' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 8l-9-5-9 5v8l9 5 9-5z"/></svg>',
            'book' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/></svg>',
            'ledger' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>',
            'chart' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19V5m6 14V9m6 10V12m6 7H4"/></svg>',
            default => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/></svg>',
        };
    };

    $navItem = function (bool $active) {
        return $active
            ? 'flex items-center gap-3 rounded-xl bg-blue-50 px-3 py-2 text-sm font-semibold text-blue-700 ring-1 ring-blue-100'
            : 'flex items-center gap-3 rounded-xl px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900';
    };
@endphp

<aside
    class="hidden h-screen border-r border-slate-200 bg-white lg:flex lg:w-64 lg:flex-col [.sidebar-collapsed_&]:lg:w-20"
>
    <div class="flex h-full flex-col px-4 py-6">
        <div class="flex items-center gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-4 justify-start [.sidebar-collapsed_&]:justify-center">
            <div class="flex h-10 w-10 items-center justify-center rounded-full bg-slate-900 text-sm font-semibold text-white">
                {{ Str::upper(Str::substr($user?->name ?? 'U', 0, 1)) }}
            </div>
            <div class="min-w-0 [.sidebar-collapsed_&]:hidden">
                <p class="truncate text-sm font-semibold text-slate-900">{{ $user?->name ?? '-' }}</p>
                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $role }}</p>
            </div>
        </div>

        <div class="mt-6 space-y-6">
            @foreach ($sections as $section => $items)
                <div>
                    <p class="px-2 text-xs font-semibold uppercase tracking-wider text-slate-400 [.sidebar-collapsed_&]:hidden">{{ $section }}</p>
                    <nav class="mt-2 space-y-1">
                        @foreach ($items as $item)
                            <a
                                class="{{ $navItem(request()->routeIs($item['active'])) }} justify-start [.sidebar-collapsed_&]:justify-center [.sidebar-collapsed_&]:gap-0"
                                href="{{ route($item['route']) }}"
                                title="{{ $item['label'] }}"
                            >
                                <span class="text-slate-500" aria-hidden="true">{!! $icon($item['icon']) !!}</span>
                                <span class="truncate [.sidebar-collapsed_&]:hidden">{{ $item['label'] }}</span>
                            </a>
                        @endforeach
                    </nav>
                </div>
            @endforeach
        </div>

        <div class="mt-auto pt-6">
            <div class="mb-4 border-t border-slate-200 pt-4"></div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button
                    type="submit"
                    class="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900"
                >
                    Logout
                </button>
            </form>
        </div>
    </div>
</aside>

<div
    class="fixed inset-0 z-40 flex lg:hidden"
    x-cloak
    x-show="mobileOpen"
    x-transition
>
    <div class="fixed inset-0 bg-slate-900/50" @click="closeMobile()"></div>
    <div class="relative h-full w-72 bg-white shadow-xl">
        <div class="flex items-center justify-between border-b border-slate-200 px-4 py-4">
            <div class="text-sm font-semibold text-slate-900">Menu</div>
            <button class="text-slate-500" @click="closeMobile()" aria-label="Tutup menu">
                <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div class="px-4 py-4">
            @foreach ($sections as $section => $items)
                <div class="mb-6">
                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">{{ $section }}</p>
                    <nav class="mt-2 space-y-1">
                        @foreach ($items as $item)
                            <a
                                class="{{ $navItem(request()->routeIs($item['active'])) }}"
                                href="{{ route($item['route']) }}"
                            >
                                <span class="text-slate-500" aria-hidden="true">{!! $icon($item['icon']) !!}</span>
                                <span class="truncate">{{ $item['label'] }}</span>
                            </a>
                        @endforeach
                    </nav>
                </div>
            @endforeach
        </div>
    </div>
</div>
