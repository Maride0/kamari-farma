@php
    $user = auth()->user();
    $role = $user->role ?? 'user';

    $nav = [
        'dokter' => [
            'Main' => [
                ['label' => 'Dashboard', 'route' => 'dokter.ui.dashboard', 'active' => 'dokter.ui.dashboard', 'icon' => 'home'],
                ['label' => 'Antrean', 'route' => 'dokter.ui.antrian.index', 'active' => 'dokter.ui.antrian.index', 'icon' => 'queue'],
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
            ],
            'Operasional' => [
                ['label' => 'Pendaftaran', 'route' => 'kasir.pendaftaran.index', 'active' => 'kasir.pendaftaran.*', 'icon' => 'clipboard'],
                ['label' => 'Antrean', 'route' => 'kasir.antrean.index', 'active' => 'kasir.antrean.*', 'icon' => 'queue'],
                ['label' => 'POS', 'route' => 'kasir.pos.index', 'active' => 'kasir.pos.*', 'icon' => 'cart'],
                ['label' => 'Riwayat', 'route' => 'kasir.riwayat.index', 'active' => 'kasir.riwayat.*', 'icon' => 'history'],
            ],
            'Pasien' => [
                ['label' => 'Pasien', 'route' => 'kasir.pasien.index', 'active' => 'kasir.pasien.*', 'icon' => 'user'],
            ],
        ],
        'admin' => [
            'Utama' => [
                ['label' => 'Dashboard', 'route' => 'admin.dashboard', 'active' => 'admin.dashboard', 'icon' => 'home'],
            ],
            'Master Data' => [
                [
                    'label' => 'User',
                    'icon' => 'user',
                    'children' => [
                        ['label' => 'User', 'route' => 'admin.users.index', 'active' => 'admin.users.*'],
                        ['label' => 'Dokter', 'route' => 'admin.dokter.index', 'active' => 'admin.dokter.*'],
                    ],
                ],
                [
                    'label' => 'Items',
                    'icon' => 'box',
                    'children' => [
                        ['label' => 'Items', 'route' => 'admin.items.index', 'active' => 'admin.items.*'],
                        ['label' => 'Satuan', 'route' => 'admin.satuan.index', 'active' => 'admin.satuan.*'],
                    ],
                ],
                ['label' => 'COA', 'route' => 'admin.coa.index', 'active' => 'admin.coa.*', 'icon' => 'book'],
            ],
            'Operasional' => [
                ['label' => 'Jadwal Praktik', 'route' => 'admin.schedules.index', 'active' => 'admin.schedules.*', 'icon' => 'clipboard'],
            ],
            'Laporan' => [
                ['label' => 'Jurnal Umum', 'route' => 'admin.laporan.jurnal-umum', 'active' => 'admin.laporan.jurnal-umum', 'icon' => 'ledger'],
                ['label' => 'Buku Besar', 'route' => 'admin.laporan.buku-besar', 'active' => 'admin.laporan.buku-besar', 'icon' => 'ledger'],
                ['label' => 'Laporan Pendapatan', 'route' => 'admin.laporan.penjualan', 'active' => 'admin.laporan.penjualan', 'icon' => 'chart'],
                ['label' => 'Laporan Honor Dokter', 'route' => 'admin.laporan.jasa-dokter', 'active' => 'admin.laporan.jasa-dokter', 'icon' => 'chart'],
            ],
            'System' => [
                ['label' => 'Settings', 'route' => 'admin.settings.index', 'active' => 'admin.settings.*', 'icon' => 'gear'],
            ],
        ],
        'apoteker' => [
            'Operasional' => [
                ['label' => 'Antrean Obat', 'route' => 'apoteker.queue.index', 'active' => 'apoteker.queue.*', 'icon' => 'queue'],
            ],
        ],
    ];

    $accent = match ($role) {
        'kasir' => ['active' => 'bg-teal-50 text-teal-700 ring-teal-100', 'text' => 'text-teal-700', 'surface' => 'bg-white bg-gradient-to-b from-teal-50/40 to-teal-50/40'],
        'dokter' => ['active' => 'bg-indigo-50 text-indigo-700 ring-indigo-100', 'text' => 'text-indigo-700', 'surface' => 'bg-white bg-gradient-to-b from-indigo-50/40 to-indigo-50/40'],
        'apoteker' => ['active' => 'bg-emerald-50 text-emerald-700 ring-emerald-100', 'text' => 'text-emerald-700', 'surface' => 'bg-white bg-gradient-to-b from-emerald-50/40 to-emerald-50/40'],
        default => ['active' => 'bg-blue-50 text-blue-700 ring-blue-100', 'text' => 'text-blue-700', 'surface' => 'bg-white bg-gradient-to-b from-blue-50/40 to-blue-50/40'],
    };
    $sections = $nav[$role] ?? [];
    $footerSections = [];
    if ($role === 'admin' && isset($sections['System'])) {
        $footerSections['System'] = $sections['System'];
        unset($sections['System']);
    }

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
            'gear' => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path stroke-linecap="round" stroke-linejoin="round" d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3 1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8 1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>',
            default => '<svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/></svg>',
        };
    };

    $navItem = function (bool $active) use ($accent) {
        return $active
            ? 'flex items-center gap-3 rounded-xl px-3 py-2 text-sm font-semibold ring-1 '.$accent['active']
            : 'flex items-center gap-3 rounded-xl px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900';
    };

    $childItem = function (bool $active) use ($accent) {
        return $active
            ? 'flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold '.$accent['active']
            : 'flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900';
    };
@endphp

<aside
    class="sticky top-0 hidden h-screen max-h-screen shrink-0 self-start overflow-hidden border-r border-slate-200 {{ $accent['surface'] }} lg:flex lg:w-64 lg:flex-col [.sidebar-collapsed_&]:lg:w-20"
>
    <div class="flex h-full min-h-0 flex-col overflow-y-auto overscroll-contain px-4 py-6">
        <div class="mb-4 flex shrink-0 justify-center [.sidebar-collapsed_&]:hidden" data-pharmacy-brand>
            <x-application-logo class="h-auto w-40 max-w-full" />
        </div>
        <div class="flex shrink-0 items-center gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-4 justify-start [.sidebar-collapsed_&]:justify-center">
            <div class="flex h-10 w-10 items-center justify-center rounded-full bg-slate-900 text-sm font-semibold text-white">
                {{ Str::upper(Str::substr($user?->name ?? 'U', 0, 1)) }}
            </div>
            <div class="min-w-0 [.sidebar-collapsed_&]:hidden">
                <p class="truncate text-sm font-semibold text-slate-900">{{ $user?->name ?? '-' }}</p>
                <p class="text-xs font-semibold uppercase tracking-wider {{ $accent['text'] }}" data-role-accent="{{ $role }}">{{ $role }}</p>
            </div>
        </div>

        <div class="mt-6 flex-1 space-y-6 pr-1">
            @foreach ($sections as $section => $items)
                <div>
                    <p class="px-2 text-xs font-semibold uppercase tracking-wider text-slate-400 [.sidebar-collapsed_&]:hidden">{{ $section }}</p>
                    <nav class="mt-2 space-y-1">
                        @foreach ($items as $item)
                            @if (isset($item['children']))
                                @php
                                    $isChildActive = collect($item['children'])->contains(fn ($child) => request()->routeIs($child['active']));
                                @endphp
                                <div x-data="{ open: {{ $isChildActive ? 'true' : 'false' }} }">
                                    <button
                                        type="button"
                                        class="{{ $navItem(false) }} w-full justify-start [.sidebar-collapsed_&]:justify-center [.sidebar-collapsed_&]:gap-0"
                                        @click="open = !open"
                                        title="{{ $item['label'] }}"
                                    >
                                        <span class="text-slate-500" aria-hidden="true">{!! $icon($item['icon']) !!}</span>
                                        <span class="truncate [.sidebar-collapsed_&]:hidden">{{ $item['label'] }}</span>
                                        <span class="ml-auto text-slate-400 [.sidebar-collapsed_&]:hidden" aria-hidden="true">
                                            <svg class="h-4 w-4 transition-transform" viewBox="0 0 20 20" fill="currentColor" :class="{ 'rotate-180': open }">
                                                <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                            </svg>
                                        </span>
                                    </button>
                                    <div
                                        class="mt-1 space-y-1 pl-7 [.sidebar-collapsed_&]:hidden"
                                        x-show="open"
                                        x-transition
                                    >
                                        @foreach ($item['children'] as $child)
                                            <a
                                                class="{{ $childItem(request()->routeIs($child['active'])) }}"
                                                href="{{ route($child['route']) }}"
                                                title="{{ $child['label'] }}"
                                            >
                                                <span class="h-1.5 w-1.5 rounded-full bg-slate-300" aria-hidden="true"></span>
                                                <span class="truncate">{{ $child['label'] }}</span>
                                            </a>
                                        @endforeach
                                    </div>
                                </div>
                            @else
                                <a
                                    class="{{ $navItem(request()->routeIs($item['active'])) }} justify-start [.sidebar-collapsed_&]:justify-center [.sidebar-collapsed_&]:gap-0"
                                    href="{{ route($item['route']) }}"
                                    title="{{ $item['label'] }}"
                                >
                                    <span class="text-slate-500" aria-hidden="true">{!! $icon($item['icon']) !!}</span>
                                    <span class="truncate [.sidebar-collapsed_&]:hidden">{{ $item['label'] }}</span>
                                </a>
                            @endif
                        @endforeach
                    </nav>
                </div>
            @endforeach
        </div>

        <div class="mt-auto shrink-0 pt-6">
            <div class="mb-4 border-t border-slate-200 pt-4"></div>
            @foreach ($footerSections as $section => $items)
                <div class="mb-4">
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
    <div class="relative h-full max-h-full w-72 overflow-y-auto overscroll-contain {{ $accent['surface'] }} shadow-xl">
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
                            @if (isset($item['children']))
                                @php
                                    $isChildActive = collect($item['children'])->contains(fn ($child) => request()->routeIs($child['active']));
                                @endphp
                                <div x-data="{ open: {{ $isChildActive ? 'true' : 'false' }} }">
                                    <button
                                        type="button"
                                        class="{{ $navItem($isChildActive) }} w-full justify-between"
                                        @click="open = !open"
                                    >
                                        <span class="flex items-center gap-3">
                                            <span class="text-slate-500" aria-hidden="true">{!! $icon($item['icon']) !!}</span>
                                            <span class="truncate">{{ $item['label'] }}</span>
                                        </span>
                                        <svg class="h-4 w-4 text-slate-400 transition-transform" viewBox="0 0 20 20" fill="currentColor" :class="{ 'rotate-180': open }">
                                            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                        </svg>
                                    </button>
                                    <div class="mt-1 space-y-1 pl-7" x-show="open" x-transition>
                                        @foreach ($item['children'] as $child)
                                            <a
                                                class="{{ $childItem(request()->routeIs($child['active'])) }}"
                                                href="{{ route($child['route']) }}"
                                            >
                                                <span class="h-1.5 w-1.5 rounded-full bg-slate-300" aria-hidden="true"></span>
                                                <span class="truncate">{{ $child['label'] }}</span>
                                            </a>
                                        @endforeach
                                    </div>
                                </div>
                            @else
                                <a
                                    class="{{ $navItem(request()->routeIs($item['active'])) }}"
                                    href="{{ route($item['route']) }}"
                                >
                                    <span class="text-slate-500" aria-hidden="true">{!! $icon($item['icon']) !!}</span>
                                    <span class="truncate">{{ $item['label'] }}</span>
                                </a>
                            @endif
                        @endforeach
                    </nav>
                </div>
            @endforeach
            @foreach ($footerSections as $section => $items)
                <div class="mb-6 border-t border-slate-200 pt-4">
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
