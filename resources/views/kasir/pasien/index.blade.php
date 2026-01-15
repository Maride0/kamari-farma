<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xl font-semibold text-slate-800">Master Pasien</h2>
            <a
                href="{{ route('kasir.pasien.create') }}"
                class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
            >
                + Pasien Baru
            </a>
        </div>
    </x-slot>

    <div class="min-h-[calc(100vh-120px)] bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-6xl space-y-6">
            @if (session('success'))
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                    {{ session('success') }}
                </div>
            @endif

            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <form method="GET" class="flex flex-wrap items-end gap-3">
                    <div class="flex-1">
                        <label class="text-sm font-semibold text-slate-700">Cari pasien</label>
                        <input
                            type="text"
                            name="q"
                            value="{{ $search }}"
                            placeholder="Nama pasien, no RM, atau no telp"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>
                    <button
                        type="submit"
                        class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        Cari
                    </button>
                    <a
                        href="{{ route('kasir.pasien.index') }}"
                        class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                    >
                        Reset
                    </a>
                </form>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                <form method="POST" action="{{ route('kasir.pasien.bulk-delete') }}" data-bulk-form>
                    @csrf
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
                        <div class="text-sm text-slate-600">
                            Pilih pasien yang ingin dihapus.
                        </div>
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-100 disabled:cursor-not-allowed disabled:opacity-50"
                            data-bulk-delete
                            disabled
                            onclick="return confirm('Hapus pasien terpilih? Data yang sudah dipakai akan dilewati.')"
                        >
                            Hapus Terpilih
                        </button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200 text-sm">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">
                                        <input type="checkbox" data-select-all />
                                    </th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">ID</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">No RM</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Nama</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">Jenis Kelamin</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-600">No Telp</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-600">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 bg-white">
                                @forelse ($pasiens as $pasien)
                                    <tr>
                                        <td class="px-4 py-3">
                                            <input
                                                type="checkbox"
                                                name="ids[]"
                                                value="{{ $pasien->id_pasien }}"
                                                class="h-4 w-4 rounded border-slate-300 text-slate-700"
                                                data-row-checkbox
                                            />
                                        </td>
                                        <td class="px-4 py-3 text-xs font-mono text-slate-600">{{ $pasien->id_pasien }}</td>
                                        <td class="px-4 py-3 text-sm text-slate-700">{{ $pasien->no_rm }}</td>
                                        <td class="px-4 py-3 text-sm font-semibold text-slate-800">{{ $pasien->nama_pasien }}</td>
                                        <td class="px-4 py-3 text-sm text-slate-700">{{ $pasien->jenis_kelamin }}</td>
                                        <td class="px-4 py-3 text-sm text-slate-700">{{ $pasien->no_telp ?? '-' }}</td>
                                        <td class="px-4 py-3 text-right">
                                            <a
                                                href="{{ route('kasir.pasien.edit', $pasien) }}"
                                                class="inline-flex items-center rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                            >
                                                Edit
                                            </a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">
                                            Belum ada data pasien.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </form>
                <div class="border-t border-slate-200 px-4 py-3">
                    {{ $pasiens->links() }}
                </div>
            </div>
        </div>
    </div>
</x-app-layout>

<script>
    (function () {
        const form = document.querySelector('[data-bulk-form]');
        if (!form) return;

        const selectAll = form.querySelector('[data-select-all]');
        const checkboxes = Array.from(form.querySelectorAll('[data-row-checkbox]'));
        const deleteButton = form.querySelector('[data-bulk-delete]');

        const syncButton = () => {
            const anyChecked = checkboxes.some((box) => box.checked);
            deleteButton.disabled = !anyChecked;
        };

        if (selectAll) {
            selectAll.addEventListener('change', () => {
                checkboxes.forEach((box) => {
                    box.checked = selectAll.checked;
                });
                syncButton();
            });
        }

        checkboxes.forEach((box) => {
            box.addEventListener('change', () => {
                if (selectAll) {
                    selectAll.checked = checkboxes.every((item) => item.checked);
                }
                syncButton();
            });
        });

        syncButton();
    })();
</script>
