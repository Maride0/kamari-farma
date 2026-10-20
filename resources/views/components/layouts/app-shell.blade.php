@props([
    'title' => null,
])

@php
    $disableShell = request()->routeIs('kasir.transaksi.invoice');

    // Kasir dashboard only (route + fallback path)
    $isKasirDashboard = request()->routeIs('kasir.dashboard') || request()->is('kasir');
@endphp

@if ($disableShell)
    <div class="min-h-screen bg-slate-50 text-slate-900">
        {{ $slot }}
    </div>
@else
    <div x-data="appShell" x-init="init()" class="h-screen overflow-hidden bg-slate-50 text-slate-900">
        <div class="flex h-full min-h-0 overflow-hidden">
            <x-layouts.sidebar />

            <div class="flex h-full min-h-0 min-w-0 flex-1 flex-col overflow-hidden">
                {{-- (optional) hide burger/toggle on dashboard --}}
                <x-layouts.topbar
                    :title="$title"
                    :hideToggle="$isKasirDashboard"
                />

                {{-- ✅ FIX: konsisten padding, dashboard tidak mepet --}}
                <main class="min-h-0 flex-1 overflow-y-auto overscroll-contain py-6 px-4 sm:px-6 lg:px-8">
                    @if (session('success'))
                        <x-ui.alert type="success" class="mb-4">{{ session('success') }}</x-ui.alert>
                    @endif

                    @if (session('error'))
                        <x-ui.alert type="error" class="mb-4">{{ session('error') }}</x-ui.alert>
                    @endif

                    @if ($errors->any())
                        <x-ui.alert type="error" class="mb-4">
                            <ul class="list-disc space-y-1 pl-5">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </x-ui.alert>
                    @endif

                    {{ $slot }}
                </main>
            </div>
        </div>
    </div>

    <script>
        window.appShell = window.appShell || (() => ({
            collapsed: false,
            mobileOpen: false,
            init() {
                const stored = localStorage.getItem('ui.sidebar.collapsed');
                this.collapsed = stored === 'true';
            },
            toggleSidebar() {
                this.collapsed = !this.collapsed;
                localStorage.setItem('ui.sidebar.collapsed', this.collapsed ? 'true' : 'false');
            },
            openMobile() {
                this.mobileOpen = true;
            },
            closeMobile() {
                this.mobileOpen = false;
            },
        }));

        document.addEventListener('alpine:init', () => {
            Alpine.data('appShell', window.appShell);
        });
    </script>
@endif

@if (request()->routeIs('kasir.dashboard', 'kasir.pendaftaran.index', 'kasir.antrean.index'))
    <script src="{{ asset('js/queue-submit-once.js') }}" defer></script>
@endif
