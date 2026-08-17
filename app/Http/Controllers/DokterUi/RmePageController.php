<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Http\Requests\RmeDraftRequest;
use App\Http\Requests\RmeFinalizeRequest;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Icd10Code;
use App\Models\Item;
use App\Models\Rme;
use App\Services\RmeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Illuminate\Validation\Rule;
use RuntimeException;

class RmePageController extends Controller
{
    public function show(Rme $rme, RmeService $service): View|RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->status_rme === 'draft' && (! $rme->id_dokter || $rme->id_dokter === $dokter->id_dokter)) {
            try {
                $rme = $service->claim($rme, $dokter);
            } catch (RuntimeException $e) {
                return redirect()
                    ->route('dokter.ui.antrian')
                    ->with('error', 'RME sudah diklaim dokter lain.');
            }
        }

        $rme->load('pasien', 'eResep', 'dokter.user', 'layanan', 'icd10Code');
        $icd10Codes = Icd10Code::orderBy('code')->get();

        return view('dokter.ui.rme_show', [
            'rme' => $rme,
            'dokter' => $dokter,
            'icd10Options' => $icd10Codes,
        ]);
    }

    public function claim(Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        try {
            $service->claim($rme, $dokter);
        } catch (RuntimeException $e) {
            return back()->withErrors(['claim' => $e->getMessage()]);
        }

        return back()->with('success', 'RME berhasil diklaim.');
    }

    public function update(RmeDraftRequest $request, Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->status_rme === 'final' && $this->hasLayananInput($request)) {
            return back()->withErrors(['layanan' => 'RME sudah final, layanan tidak bisa diubah.']);
        }

        $payload = $request->validated();
        $icd10IdProvided = array_key_exists('icd10_code_id', $payload);
        $icd10 = null;

        if ($icd10IdProvided && $payload['icd10_code_id']) {
            $icd10 = Icd10Code::find($payload['icd10_code_id']);
            if ($icd10) {
                $payload['diagnosis'] = $icd10->code.' - '.$icd10->name;
                $payload['icd10_code_id'] = $icd10->id;
            }
        } elseif ($icd10IdProvided) {
            $payload['icd10_code_id'] = null;
            $payload['diagnosis'] = null;
        }

        $layananRows = $this->validateLayananRows($request, $rme);

        try {
            $service->updateDraft($rme, $dokter, $payload, $layananRows);
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['rme' => $e->getMessage()]);
        }

        return back()->with('success', 'RME tersimpan.');
    }

    public function finalize(RmeFinalizeRequest $request, Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->status_rme === 'final' && $this->hasLayananInput($request)) {
            return back()->withErrors(['layanan' => 'RME sudah final, layanan tidak bisa diubah.']);
        }

        $payload = $request->validated();
        $icd10IdProvided = array_key_exists('icd10_code_id', $payload);
        $icd10 = null;

        if ($icd10IdProvided && $payload['icd10_code_id']) {
            $icd10 = Icd10Code::find($payload['icd10_code_id']);
            if ($icd10) {
                $payload['diagnosis'] = $icd10->code.' - '.$icd10->name;
                $payload['icd10_code_id'] = $icd10->id;
            }
        } elseif ($icd10IdProvided) {
            $payload['icd10_code_id'] = null;
            $payload['diagnosis'] = null;
        }

        $layananRows = $this->validateLayananRows($request, $rme);

        try {
            $service->updateDraft($rme, $dokter, $payload, $layananRows);
            $service->finalize($rme, $dokter);
        } catch (RuntimeException $e) {
            return back()->withErrors(['rme' => $e->getMessage()]);
        }

        return back()->with('success', 'RME difinalkan.');
    }

    public function createEResep(Rme $rme): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            return back()->withErrors(['eresep' => 'RME bukan milik dokter ini.']);
        }

        if (! Schema::hasColumn('e_reseps', 'source')) {
            return back()->withErrors(['eresep' => 'Kolom source belum tersedia. Jalankan migrasi e-Resep terbaru.']);
        }

        $eresep = DB::transaction(function () use ($rme) {
            $existing = EResep::where('id_rme', $rme->id_rme)->first();
            if ($existing) {
                return $existing->refresh();
            }

            $eresep = new EResep([
                'id_eresep' => $this->generateId('ERSP'),
                'id_rme' => $rme->id_rme,
                'tgl_eresep' => now()->toDateString(),
                'status_eresep' => 'draft',
                'source' => 'internal',
            ]);
            $eresep->save();

            return $eresep->refresh();
        });

        return redirect()
            ->route('dokter.ui.eresep.show', $eresep)
            ->with('success', 'e-Resep dibuat.');
    }

    public function cancel(Rme $rme): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            return back()->withErrors(['rme' => 'RME bukan milik dokter ini.']);
        }

        if ($rme->status_rme !== 'draft') {
            return back()->withErrors(['rme' => 'RME hanya bisa dibatalkan saat status DRAFT.']);
        }

        if ($rme->eResep()->exists()) {
            return back()->withErrors(['rme' => 'RME sudah memiliki e-Resep, tidak bisa dibatalkan.']);
        }

        $rme->delete();

        return redirect()
            ->route('dokter.ui.rme.index')
            ->with('success', 'Rekam medis berhasil dibatalkan.');
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }

    private function hasLayananInput(\Illuminate\Http\Request $request): bool
    {
        return $request->has('layanan_jenis')
            || $request->has('layanan_item_id')
            || $request->has('layanan_nama')
            || $request->has('layanan_qty')
            || $request->has('layanan_tarif')
            || $request->has('layanan_catatan')
            || $request->has('layanan_id');
    }

    private function validateLayananRows(\Illuminate\Http\Request $request, Rme $rme): ?array
    {
        if (! $this->hasLayananInput($request)) {
            return null;
        }

        $ids = (array) $request->input('layanan_id', []);
        $jenis = (array) $request->input('layanan_jenis', []);
        $itemIds = (array) $request->input('layanan_item_id', []);
        $qty = (array) $request->input('layanan_qty', []);
        $catatan = (array) $request->input('layanan_catatan', []);

        $max = max(count($ids), count($jenis), count($itemIds), count($qty), count($catatan));
        $rows = [];

        for ($i = 0; $i < $max; $i++) {
            $row = [
                'id' => $ids[$i] ?? null,
                'jenis' => trim((string) ($jenis[$i] ?? '')),
                'item_id' => trim((string) ($itemIds[$i] ?? '')),
                'qty' => $qty[$i] ?? null,
                'catatan' => trim((string) ($catatan[$i] ?? '')),
            ];

            $isEmpty = $row['jenis'] === ''
                && $row['item_id'] === ''
                && ($row['qty'] === null || $row['qty'] === '')
                && $row['catatan'] === '';

            if (! $row['id'] && $isEmpty) {
                continue;
            }

            $rows[] = $row;
        }

        $validator = Validator::make(
            ['rows' => $rows],
            [
                'rows.*.id' => ['nullable', 'integer', 'exists:rme_layanans,id'],
                'rows.*.jenis' => ['required', 'in:tindakan,lab,imunisasi'],
                'rows.*.item_id' => ['required', Rule::exists('items', 'id_item')->where('tipe_item', 'jasa')],
                'rows.*.qty' => ['required', 'integer', 'min:1'],
                'rows.*.catatan' => ['nullable', 'string'],
            ],
            [
                'rows.*.jenis.required' => 'Jenis layanan wajib diisi.',
                'rows.*.jenis.in' => 'Jenis layanan tidak valid.',
                'rows.*.item_id.required' => 'Layanan wajib dipilih.',
                'rows.*.item_id.exists' => 'Layanan tidak valid.',
                'rows.*.qty.required' => 'Qty layanan wajib diisi.',
                'rows.*.qty.min' => 'Qty layanan minimal 1.',
            ]
        );

        $validator->after(function ($validator) use ($rows, $rme) {
            if (! $rows) {
                return;
            }

            $validIds = $rme->layanan()->pluck('id')->all();
            foreach ($rows as $row) {
                if ($row['id'] && ! in_array((int) $row['id'], $validIds, true)) {
                    $validator->errors()->add('layanan_id', 'Layanan tidak sesuai dengan RME.');
                    break;
                }
            }
        });

        $validator->validate();

        $itemMap = Item::query()
            ->whereIn('id_item', array_unique(array_column($rows, 'item_id')))
            ->get(['id_item', 'nama_item', 'harga_default'])
            ->keyBy('id_item');

        return collect($rows)->map(function ($row) use ($itemMap) {
            $item = $itemMap->get($row['item_id']);

            return [
                'id' => $row['id'],
                'jenis' => $row['jenis'],
                'nama' => $item?->nama_item ?? $row['item_id'],
                'qty' => (int) $row['qty'],
                'tarif' => (int) ($item?->harga_default ?? 0),
                'catatan' => $row['catatan'],
            ];
        })->all();
    }

    private function currentDokter(): ?Dokter
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        return $user->dokter;
    }
}
