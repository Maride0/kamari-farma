<x-admin-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-xl font-semibold text-slate-800">{{ $user->exists ? 'Edit Pengguna' : 'Tambah Pengguna' }}</h2>
                <p class="text-xs text-slate-500">Kelola akun admin, kasir, dokter, dan apoteker.</p>
            </div>
            <a
                href="{{ route('admin.users.index') }}"
                class="inline-flex items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
            >
                Kembali
            </a>
        </div>
    </x-slot>

    <div class="bg-slate-50 px-4 py-6 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-3xl">
            <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <form method="POST" action="{{ $user->exists ? route('admin.users.update', $user) : route('admin.users.store') }}" class="space-y-4">
                    @csrf
                    @if ($user->exists)
                        @method('PUT')
                    @endif

                    <div>
                        <label class="text-sm font-semibold text-slate-700">Nama</label>
                        <input
                            type="text"
                            name="name"
                            value="{{ old('name', $user->name) }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700">Username</label>
                        <input
                            type="text"
                            name="username"
                            value="{{ old('username', $user->username) }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700">Email</label>
                        <input
                            type="email"
                            name="email"
                            value="{{ old('email', $user->email) }}"
                            class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                        />
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Role</label>
                            <select
                                name="role"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            >
                                <option value="admin" @selected(old('role', $user->role) === 'admin')>Admin</option>
                                <option value="kasir" @selected(old('role', $user->role) === 'kasir')>Kasir</option>
                                <option value="dokter" @selected(old('role', $user->role) === 'dokter')>Dokter</option>
                                <option value="apoteker" @selected(old('role', $user->role) === 'apoteker')>Apoteker</option>
                            </select>
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Status</label>
                            <select
                                name="status"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            >
                                <option value="active" @selected(old('status', $user->status) === 'active')>Aktif</option>
                                <option value="inactive" @selected(old('status', $user->status) === 'inactive')>Nonaktif</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Password</label>
                            <input
                                type="password"
                                name="password"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            />
                            <p class="mt-1 text-xs text-slate-500">Kosongkan jika tidak ingin mengubah.</p>
                        </div>
                        <div>
                            <label class="text-sm font-semibold text-slate-700">Konfirmasi Password</label>
                            <input
                                type="password"
                                name="password_confirmation"
                                class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-slate-300 focus:outline-none"
                            />
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <button
                            type="submit"
                            class="inline-flex items-center rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
                        >
                            {{ $user->exists ? 'Simpan Perubahan' : 'Simpan Pengguna' }}
                        </button>
                        <a
                            href="{{ route('admin.users.index') }}"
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
