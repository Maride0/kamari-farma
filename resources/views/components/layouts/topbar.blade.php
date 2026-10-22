@props([
    'title' => null,
    'hideToggle' => false,
    'showBrand' => false,
])

@php
    $user = auth()->user();
    $roleLabel = strtoupper($user->role ?? 'USER');
@endphp

<header class="border-b border-slate-200 bg-white">
    <div class="flex h-14 items-center justify-between px-4 sm:px-6 lg:px-8">
        <div class="flex items-center gap-3">
            @if ($showBrand)
                <x-application-logo class="h-10 w-20 shrink-0 sm:w-24" />
            @endif
            <div>
                {{-- Page titles remain in the main content; keep the profile/navigation bar compact. --}}
                <p class="text-xs text-slate-500">{{ $roleLabel }}</p>
            </div>
        </div>

        <div class="flex items-center gap-3">
            @if (trim($slot ?? '') !== '')
                <div class="flex items-center gap-2">
                    {{ $slot }}
                </div>
            @endif

            <div class="relative flex items-center gap-3" x-data="{ open: false }">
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
                x-cloak
                class="absolute right-0 top-12 z-30 w-48 rounded-xl border border-slate-200 bg-white p-2 shadow-lg"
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
    </div>
</header>
