<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DokterController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->input('q'));

        $query = Dokter::query()->with('user');

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('id_dokter', 'like', "%{$search}%")
                    ->orWhere('spesialisasi', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $dokters = $query
            ->orderBy('id_dokter')
            ->paginate(10)
            ->withQueryString();

        return view('admin.dokter.index', compact('dokters', 'search'));
    }

    public function create(): View
    {
        $usedUserIds = Dokter::pluck('user_id')->all();
        $users = User::where('role', 'dokter')
            ->whereNotIn('id', $usedUserIds)
            ->orderBy('name')
            ->get();

        return view('admin.dokter.form', [
            'dokter' => new Dokter,
            'users' => $users,
            'defaultFeePercent' => config('kamari.dokter_fee_percent', 0.5) * 100,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePayload($request);

        DB::transaction(function () use (&$validated) {
            if (empty($validated['id_dokter'])) {
                $validated['id_dokter'] = $this->generateDokterId();
            }

            Dokter::create($validated);
        });

        return redirect()
            ->route('admin.dokter.index')
            ->with('success', 'Dokter berhasil dibuat.');
    }

    public function edit(Dokter $dokter): View
    {
        $usedUserIds = Dokter::where('user_id', '!=', $dokter->user_id)
            ->pluck('user_id')
            ->all();
        $users = User::where('role', 'dokter')
            ->whereNotIn('id', $usedUserIds)
            ->orderBy('name')
            ->get();

        return view('admin.dokter.form', [
            'dokter' => $dokter,
            'users' => $users,
            'defaultFeePercent' => config('kamari.dokter_fee_percent', 0.5) * 100,
        ]);
    }

    public function update(Request $request, Dokter $dokter): RedirectResponse
    {
        $validated = $this->validatePayload($request, $dokter->id_dokter, $dokter->user_id);
        unset($validated['id_dokter']);

        $dokter->update($validated);

        return redirect()
            ->route('admin.dokter.index')
            ->with('success', 'Dokter berhasil diperbarui.');
    }

    public function destroy(Dokter $dokter): RedirectResponse
    {
        $dokter->assertUnreferenced();
        try {
            $dokter->delete();
        } catch (QueryException) {
            return redirect()->back()->with('error', 'Dokter sudah memiliki riwayat dan tidak dapat dihapus. Nonaktifkan akun pengguna dokter jika aksesnya harus dihentikan.');
        }

        return redirect()
            ->back()
            ->with('success', 'Dokter berhasil dihapus.');
    }

    private function validatePayload(Request $request, ?string $ignoreDokterId = null, ?int $ignoreUserId = null): array
    {
        $rules = [
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id'),
                Rule::unique('dokters', 'user_id')->ignore($ignoreUserId, 'user_id'),
            ],
            'nomor_str' => ['nullable', 'string', 'max:50'],
            'nomor_izin_praktik' => ['nullable', 'string', 'max:50'],
            'spesialisasi' => ['required', Rule::in(['umum', 'gigi', 'anak', 'penyakit_dalam', 'lainnya'])],
            'standard_service_duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'jadwal_praktek' => ['nullable', 'string', 'max:255'],
        ];

        return $request->validate($rules, [
            'user_id.unique' => 'User dokter sudah terhubung dengan profil dokter lain.',
        ]);
    }

    private function generateDokterId(): string
    {
        $prefix = 'DKT';
        $lastId = Dokter::where('id_dokter', 'like', $prefix.'%')
            ->orderByDesc('id_dokter')
            ->value('id_dokter');

        $lastNumber = 0;
        if ($lastId && preg_match('/^DKT(\\d+)$/', $lastId, $matches)) {
            $lastNumber = (int) $matches[1];
        }

        $nextNumber = $lastNumber + 1;
        $nextId = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);

        while (Dokter::where('id_dokter', $nextId)->exists()) {
            $nextNumber++;
            $nextId = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
        }

        return $nextId;
    }
}
