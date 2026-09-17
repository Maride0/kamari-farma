<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">{{ $dokter->exists ? 'Edit Dokter' : 'Tambah Dokter' }}</h2>
                <p class="text-xs text-slate-500">Kelola data dokter dan profil praktik.</p>
            </div>
            <a
                href="{{ route('admin.dokter.index') }}"
                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
            >
                Kembali
            </a>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-3xl">
            @if ($dokter->exists)
                <a href="{{ route('admin.dokter.schedules.index', $dokter) }}" class="mb-4 inline-flex rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white">Kelola Jadwal Praktik Terstruktur</a>
            @else
                <p class="mb-4 text-sm text-slate-600">Simpan dokter, lalu buka Edit Dokter untuk mengelola jadwal praktik terstruktur.</p>
            @endif
            <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <form method="POST" action="{{ $dokter->exists ? route('admin.dokter.update', $dokter) : route('admin.dokter.store') }}" class="space-y-4">
                    @csrf
                    @if ($dokter->exists)
                        @method('PUT')
                    @endif

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="text-sm font-semibold text-slate-700">User Dokter</label>
                            <select
                                name="user_id"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            >
                                <option value="">Pilih user</option>
                                @foreach ($users as $user)
                                    <option value="{{ $user->id }}" @selected((int) old('user_id', $dokter->user_id) === $user->id)>
                                        {{ $user->name }} ({{ $user->email }})
                                    </option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-slate-500">ID Dokter akan dibuat otomatis oleh sistem.</p>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Spesialisasi</label>
                            <select
                                name="spesialisasi"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            >
                                @foreach (['umum' => 'Umum', 'gigi' => 'Gigi', 'anak' => 'Anak', 'penyakit_dalam' => 'Penyakit Dalam', 'lainnya' => 'Lainnya'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('spesialisasi', $dokter->spesialisasi) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Catatan Jadwal Lama (referensi)</label>
                            <input
                                type="text"
                                name="jadwal_praktek"
                                value="{{ old('jadwal_praktek', $dokter->jadwal_praktek) }}"
                                placeholder="Senin-Jumat, 08.00-12.00"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Nomor STR</label>
                            <input
                                type="text"
                                name="nomor_str"
                                value="{{ old('nomor_str', $dokter->nomor_str) }}"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            />
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Nomor SIP</label>
                            <input
                                type="text"
                                name="nomor_izin_praktik"
                                value="{{ old('nomor_izin_praktik', $dokter->nomor_izin_praktik) }}"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            />
                        </div>
                    </div>

                    @if ($hasFeePercent)
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Persentase Fee Dokter</label>
                            <div class="relative mt-2">
                                <input
                                    type="number"
                                    name="persentase_fee"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value="{{ old('persentase_fee', $dokter->persentase_fee) }}"
                                    class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                                />
                                <span class="absolute inset-y-0 right-3 flex items-center text-xs text-slate-500">%</span>
                            </div>
                        </div>
                    @else
                        @php
                            $globalFee = (int) max(0, min(100, (float) \App\Models\Setting::get('doctor_fee_percent', 50)));
                        @endphp
                        <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-700">
                            Persentase fee dokter mengikuti pengaturan sistem ({{ number_format($globalFee, 0) }}%).
                        </div>
                    @endif

                    <div class="flex items-center gap-2">
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
                        >
                            {{ $dokter->exists ? 'Simpan Perubahan' : 'Simpan Dokter' }}
                        </button>
                        <a
                            href="{{ route('admin.dokter.index') }}"
                            class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            Batal
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-admin-layout>
