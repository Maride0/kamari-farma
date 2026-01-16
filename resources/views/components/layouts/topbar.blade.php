@props([
    'title' => null,
])

@php
    $user = auth()->user();
    $roleLabel = strtoupper($user->role ?? 'USER');
@endphp

<header class="border-b border-slate-200 bg-white">
    <div class="flex h-16 items-center justify-between px-4 sm:px-6 lg:px-8">
        <div class="flex items-center gap-3">
            <button
                type="button"
                class="inline-flex items-center justify-center rounded-md border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-blue-500/20"
                aria-label="Toggle sidebar"
                onclick="window.toggleSidebar && window.toggleSidebar()"
            >
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" />
                </svg>
            </button>
            <div>
                <p class="text-sm font-semibold text-slate-900">{{ $title ?? 'Kamari Farma' }}</p>
                <p class="text-xs text-slate-500">{{ $roleLabel }}</p>
            </div>
        </div>

        <div class="flex items-center gap-3" x-data="{ open: false }">
            <button
                type="button"
                class="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                @click="open = !open"
                aria-haspopup="true"
                :aria-expanded="open ? 'true' : 'false'"
            >
                <span>{{ $user->name ?? '-' }}</span>
                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                </svg>
            </button>
            <div
                x-show="open"
                x-transition
                @click.away="open = false"
                class="absolute right-4 top-16 z-30 w-48 rounded-xl border border-slate-200 bg-white p-2 shadow-lg"
            >
                <a
                    href="{{ route('profile.edit') }}"
                    class="block rounded-lg px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50 hover:text-slate-900"
                >
                    Profile
                </a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button
                        type="submit"
                        class="w-full rounded-lg px-3 py-2 text-left text-sm font-medium text-slate-600 hover:bg-slate-50 hover:text-slate-900"
                    >
                        Logout
                    </button>
                </form>
            </div>
        </div>
    </div>
</header>
