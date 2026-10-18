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
use App\Models\RmeLayanan;
use App\Services\RmeLayananMaterialService;
use App\Services\RmeService;
use App\Services\RmeMedicalHistoryService;
use App\Services\ConsultationDurationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RmePageController extends Controller
{
    public function show(Rme $rme, ConsultationDurationService $duration, RmeMedicalHistoryService $history): View
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->status_rme !== Rme::STATUS_FINAL && $rme->id_dokter !== $dokter->id_dokter) {
            abort(403, 'RME aktif bukan milik dokter ini.');
        }

        $rme->load('pasien', 'eResep', 'dokter.user', 'layanan.materials.item', 'icd10Code', 'visitRegistration');
        $icd10Codes = Icd10Code::orderBy('code')->get();
        $medicalHistory = $history->previousFinalRecords($rme);

        return view('dokter.ui.rme_show', [
            'rme' => $rme,
            'dokter' => $dokter,
            'icd10Options' => $icd10Codes,
            'medicalHistory' => $medicalHistory,
            'consultationDuration' => $duration->describe($rme),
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

        return redirect()
            ->route('dokter.ui.rme.show', $rme)
            ->with('success', 'Pemeriksaan pasien dimulai.');
    }

    public function update(RmeDraftRequest $request, Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->status_rme === Rme::STATUS_FINAL && $this->hasLayananInput($request)) {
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
            $prescription = DB::transaction(function () use ($service, $rme, $dokter, $payload, $layananRows) {
                $service->updateDraft($rme, $dokter, $payload, $layananRows);

                return ! empty($payload['open_prescription'])
                    ? app(\App\Services\EResepService::class)->createFromFinalRme($rme, $dokter)
                    : null;
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['rme' => $e->getMessage()]);
        }

        if ($prescription) {
            return redirect()->route('dokter.ui.eresep.show', $prescription);
        }

        return back()->with('success', 'RME tersimpan.');
    }

    public function finalize(RmeFinalizeRequest $request, Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($rme->status_rme === Rme::STATUS_FINAL && $this->hasLayananInput($request)) {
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
            DB::transaction(function () use ($service, $rme, $dokter, $payload, $layananRows) {
                $service->updateDraft($rme, $dokter, $payload, $layananRows);
                $service->finalize($rme, $dokter);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['rme' => $e->getMessage()]);
        }

        return back()->with('success', 'RME difinalkan.');
    }

    public function updateMaterials(
        Request $request,
        Rme $rme,
        RmeLayanan $layanan,
        RmeLayananMaterialService $service
    ): RedirectResponse|JsonResponse {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        if ($layanan->id_rme !== $rme->id_rme) {
            abort(404);
        }

        $itemIds = (array) $request->input('material_item_id', []);
        $quantities = (array) $request->input('material_qty', []);
        $notes = (array) $request->input('material_note', []);
        $count = max(count($itemIds), count($quantities), count($notes));
        $rows = [];
        for ($index = 0; $index < $count; $index++) {
            $rows[] = [
                'id_item' => $itemIds[$index] ?? '',
                'qty' => $quantities[$index] ?? null,
                'catatan' => $notes[$index] ?? null,
            ];
        }

        try {
            $service->replaceMaterials($layanan, $dokter, $rows);
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Data bahan/alat habis pakai tidak valid.',
                    'errors' => $exception->errors(),
                ], 422);
            }

            $messages = collect($exception->errors())
                ->map(fn (array $errors): string => (string) ($errors[0] ?? 'Data bahan tidak valid.'))
                ->all();

            return back()->withInput()->withErrors($messages);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Bahan/alat habis pakai layanan diperbarui.',
            ]);
        }

        return back()->with('success', 'Bahan/alat habis pakai layanan diperbarui.');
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

    public function cancel(Rme $rme, RmeService $service): RedirectResponse
    {
        $dokter = $this->currentDokter();
        if (! $dokter) {
            abort(403, 'Profil dokter belum dibuat. Hubungi admin untuk mengaitkan user ke dokter.');
        }

        try {
            $service->cancel($rme, request()->user());
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['rme' => $e->getMessage()]);
        }

        return redirect()
            ->route('dokter.ui.rme.index')
            ->with('success', 'Pemeriksaan berhasil dibatalkan.');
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
                'rows.*.item_id' => ['nullable', Rule::exists('items', 'id_item')->where('tipe_item', 'jasa')->where('is_active', true)],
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

        $existingMap = $rme->layanan()
            ->whereIn('id', array_filter(array_column($rows, 'id')))
            ->get()
            ->keyBy('id');
        $itemIds = array_values(array_unique(array_filter(array_column($rows, 'item_id'))));
        $itemMap = Item::query()
            ->whereIn('id_item', $itemIds)
            ->get(['id_item', 'nama_item', 'harga_default', 'kode_akun_pendapatan'])
            ->keyBy('id_item');

        return collect($rows)->map(function ($row) use ($itemMap, $existingMap) {
            $existing = ! empty($row['id']) ? $existingMap->get((int) $row['id']) : null;
            $item = $itemMap->get($row['item_id']);

            if (! $item && $existing && ! $existing->id_item) {
                return [
                    'id' => $existing->id,
                    'item_id' => null,
                    'jenis' => $row['jenis'],
                    'nama' => $existing->nama_layanan,
                    'qty' => (int) $row['qty'],
                    'tarif' => (int) $existing->tarif,
                    'kode_akun_pendapatan' => $existing->kode_akun_pendapatan_snapshot,
                    'catatan' => $row['catatan'],
                ];
            }

            if (! $item) {
                throw \Illuminate\Validation\ValidationException::withMessages(['layanan_item_id' => 'Pilih layanan jasa yang aktif.']);
            }

            return [
                'id' => $row['id'],
                'item_id' => $item->id_item,
                'jenis' => $row['jenis'],
                'nama' => $item->nama_item,
                'qty' => (int) $row['qty'],
                'tarif' => (int) $item->harga_default,
                'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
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
