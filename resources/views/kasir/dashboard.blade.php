<x-app-layout>
    <x-ui.page-header
        title="Dashboard Kasir"
        subtitle="Ringkasan aktivitas kasir hari ini."
    />

    <div class="space-y-6">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-ui.card class="p-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Customers</p>
                <p class="mt-2 text-3xl font-bold text-slate-900">7,986</p>
                <p class="mt-1 text-xs text-slate-500">+12% this month</p>
            </x-ui.card>
            <x-ui.card class="p-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Transaction</p>
                <p class="mt-2 text-3xl font-bold text-slate-900">5,120</p>
                <p class="mt-1 text-xs text-slate-500">+5% this week</p>
            </x-ui.card>
            <x-ui.card class="p-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Sales</p>
                <p class="mt-2 text-3xl font-bold text-slate-900">28,786</p>
                <p class="mt-1 text-xs text-slate-500">Last 30 days</p>
            </x-ui.card>
            <x-ui.card class="p-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Income</p>
                <p class="mt-2 text-3xl font-bold text-slate-900">Rp 25 jt</p>
                <p class="mt-1 text-xs text-slate-500">Net revenue</p>
            </x-ui.card>
        </div>

        <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
            <x-ui.card class="p-6">
                <div class="mb-4">
                    <h3 class="text-base font-semibold text-slate-900">Sales Performance</h3>
                    <p class="mt-1 text-xs text-slate-500">Monthly sales overview</p>
                </div>
                <div class="flex h-64 items-center justify-center rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 text-sm text-slate-400">
                    Chart placeholder
                </div>
            </x-ui.card>

            <x-ui.card class="p-6">
                <div class="mb-4">
                    <h3 class="text-base font-semibold text-slate-900">Payment Methods</h3>
                </div>
                <div class="flex h-64 items-center justify-center rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 text-sm text-slate-400">
                    Chart placeholder
                </div>
            </x-ui.card>
        </div>

        <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
            <x-ui.card class="p-6">
                <div class="mb-4">
                    <h3 class="text-base font-semibold text-slate-900">Revenue Performance</h3>
                    <p class="mt-1 text-xs text-slate-500">Monthly revenue</p>
                </div>
                <div class="flex h-52 items-center justify-center rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 text-sm text-slate-400">
                    Chart placeholder
                </div>
            </x-ui.card>

            <x-ui.card class="p-6">
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Top Transaction</h3>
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
            </x-ui.card>
        </div>
    </div>
</x-app-layout>
