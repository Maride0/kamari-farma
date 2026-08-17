<x-app-layout title="Dashboard">

    {{-- KPI --}}
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Total Pasien</p>
            <p class="mt-2 text-3xl font-bold">{{ $kpi_total_pasien_hari_ini }}</p>
            <p class="mt-1 text-xs text-gray-500">Hari ini</p>
        </x-ui.card>

        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Total Transaksi</p>
            <p class="mt-2 text-3xl font-bold">{{ $kpi_total_transaksi_hari_ini }}</p>
            <p class="mt-1 text-xs text-gray-500">Hari ini</p>
        </x-ui.card>

        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Total Pendapatan</p>
            <p class="mt-2 text-3xl font-bold">{{ $kpi_total_pendapatan_hari_ini }}</p>
            <p class="mt-1 text-xs text-gray-500">Net</p>
        </x-ui.card>

        <x-ui.card>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Piutang</p>
            <p class="mt-2 text-3xl font-bold">{{ $kpi_piutang_outstanding }}</p>
            <p class="mt-1 text-xs text-gray-500">Outstanding</p>
        </x-ui.card>
    </div>

    {{-- Charts --}}
    <div class="mt-6 grid gap-6 lg:grid-cols-[2fr_1fr]">
        <x-ui.card>
            <h3 class="text-sm font-semibold">Sales Performance</h3>
            <div class="mt-4 h-64 rounded-xl border-2 border-dashed border-gray-200 bg-gray-50 flex items-center justify-center text-sm text-gray-400">
                Line chart placeholder
            </div>
        </x-ui.card>

        <x-ui.card>
            <h3 class="text-sm font-semibold">Payment Methods</h3>
            <div class="mt-4 h-64 rounded-xl border-2 border-dashed border-gray-200 bg-gray-50 flex items-center justify-center text-sm text-gray-400">
                Summary placeholder
            </div>
        </x-ui.card>
    </div>

</x-app-layout>
