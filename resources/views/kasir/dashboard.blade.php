@extends('kasir.ui.layout')

@section('content')
    <x-ui.page-header title="Dashboard" subtitle="Ringkasan aktivitas kasir hari ini">
        <x-slot name="actions">
            <x-ui.button tag="a" variant="secondary" href="{{ route('kasir.pos.index') }}">
                Buka POS
            </x-ui.button>
        </x-slot>
    </x-ui.page-header>

    {{-- KPI (mirip dokter: p-6, angka gede, tone slate) --}}
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Total Pasien</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $kpi_total_pasien_hari_ini ?? 0 }}</p>
            <p class="mt-2 text-sm text-slate-500">Hari ini</p>
        </x-ui.card>

        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Total Transaksi</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $kpi_total_transaksi_hari_ini ?? 0 }}</p>
            <p class="mt-2 text-sm text-slate-500">Hari ini</p>
        </x-ui.card>

        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Total Pendapatan</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $kpi_total_pendapatan_hari_ini ?? 'Rp 0' }}</p>
            <p class="mt-2 text-sm text-slate-500">Net (paid)</p>
        </x-ui.card>

        <x-ui.card class="p-6">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Piutang</p>
            <p class="mt-3 text-4xl font-bold text-slate-900">{{ $kpi_piutang_outstanding ?? 'Rp 0' }}</p>
            <p class="mt-2 text-sm text-slate-500">Outstanding</p>
        </x-ui.card>
    </div>

    {{-- Panel bawah (biar ga “mepet/sempit”: kasih mt-8 + layout jelas) --}}
    <div class="mt-8 grid gap-6 lg:grid-cols-3">
        <x-ui.card class="p-0 lg:col-span-2">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <div>
                    <p class="text-sm font-semibold text-slate-900">Sales Performance</p>
                    <p class="text-xs text-slate-500">Placeholder grafik penjualan</p>
                </div>
                <x-ui.button tag="button" variant="ghost">2025</x-ui.button>
            </div>

            <div class="p-5">
                <div class="flex h-64 items-center justify-center rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 text-sm text-slate-400">
                    Line chart placeholder
                </div>
            </div>
        </x-ui.card>

        <x-ui.card class="p-5">
            <p class="text-sm font-semibold text-slate-900">Metode Pembayaran</p>
            <p class="mt-1 text-xs text-slate-500">Ringkasan hari ini</p>

            <div class="mt-6 space-y-3">
                <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                    <span class="text-slate-600">Cash</span>
                    <span class="font-semibold text-slate-900">—</span>
                </div>
                <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                    <span class="text-slate-600">QRIS</span>
                    <span class="font-semibold text-slate-900">—</span>
                </div>
                <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                    <span class="text-slate-600">E-Wallet</span>
                    <span class="font-semibold text-slate-900">—</span>
                </div>
            </div>

        </x-ui.card>
    </div>
@endsection
