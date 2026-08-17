<x-admin-layout>
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-slate-800">Dashboard</h2>
            <p class="text-xs text-slate-500">Ringkasan aktivitas admin.</p>
        </div>
    </x-slot>

    <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
        <x-ui.card>
            <div class="text-sm text-slate-500">Pengguna</div>
            <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $userCount ?? '-' }}</div>
        </x-ui.card>
        <x-ui.card>
            <div class="text-sm text-slate-500">Dokter</div>
            <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $dokterCount ?? '-' }}</div>
        </x-ui.card>
        <x-ui.card>
            <div class="text-sm text-slate-500">Item</div>
            <div class="mt-2 text-2xl font-semibold text-slate-900">{{ $itemCount ?? '-' }}</div>
        </x-ui.card>
        <x-ui.card>
            <div class="text-sm text-slate-500">System Settings</div>
            <div class="mt-2">
                <a
                    href="{{ route('admin.settings.index') }}"
                    class="inline-flex items-center rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                >
                    Buka Settings
                </a>
            </div>
        </x-ui.card>
    </div>
</x-admin-layout>
