<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Http\Requests\RmeDraftRequest;
use App\Http\Requests\RmeFinalizeRequest;
use App\Models\Dokter;
use App\Models\Icd10Code;
use App\Models\Item;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Services\ConsultationDurationService;
use App\Services\RmeLayananMaterialService;
use App\Services\RmeMedicalHistoryService;
use App\Services\RmeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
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

    private function hasLayananInput(\Illuminate\Http\Request $request): bool
    {
        return $request->boolean('layanan_form_present')
            || $request->has('layanan_jenis')
            || $request->has('layanan_item_id')
            || $request->has('layanan_nama')
            || $request->has('layanan_qty')
            || $request->has('layanan_tarif')
            || $request->has('layanan_catatan')
            || $request->has('layanan_id')
            || $request->has('layanan_materials');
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
        $formKeys = (array) $request->input('layanan_key', []);
        $materialsByKey = (array) $request->input('layanan_materials', []);
        $materialGroupKeys = array_map('strval', (array) $request->input('layanan_material_group_keys', []));

        $max = max(count($ids), count($jenis), count($itemIds), count($qty), count($catatan), count($formKeys));
        $rows = [];

        for ($i = 0; $i < $max; $i++) {
            $row = [
                'id' => $ids[$i] ?? null,
                'form_key' => trim((string) ($formKeys[$i] ?? (($ids[$i] ?? null) ? 'existing_'.(int) $ids[$i] : 'legacy_'.$i))),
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
            ['rows' => $rows, 'material_groups' => $materialsByKey, 'material_group_keys' => $materialGroupKeys],
            [
                'rows.*.id' => ['nullable', 'integer', 'exists:rme_layanans,id'],
                'rows.*.form_key' => ['required', 'string', 'max:100', 'regex:/^(?:existing_[0-9]+|tmp_[A-Za-z0-9_-]+|legacy_[0-9]+)$/', 'distinct'],
                'rows.*.jenis' => ['required', 'in:tindakan,lab,imunisasi'],
                'rows.*.item_id' => ['nullable', Rule::exists('items', 'id_item')->where('tipe_item', 'jasa')->where('is_active', true)],
                'rows.*.qty' => ['required', 'integer', 'min:1'],
                'rows.*.catatan' => ['nullable', 'string'],
                'material_groups' => ['array'],
                'material_groups.*' => ['array'],
                'material_group_keys' => ['array'],
                'material_group_keys.*' => ['string', 'max:100', 'distinct'],
                'material_groups.*.*.id_item' => ['nullable', 'string', 'max:30'],
                'material_groups.*.*.qty' => ['nullable', 'numeric', 'gt:0', 'max:999999999.999'],
                'material_groups.*.*.catatan' => ['nullable', 'string', 'max:1000'],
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

        $validator->after(function ($validator) use ($rows, $rme, $materialsByKey, $materialGroupKeys) {
            if ($rows) {
                $validIds = $rme->layanan()->pluck('id')->all();
                foreach ($rows as $row) {
                    if ($row['id'] && ! in_array((int) $row['id'], $validIds, true)) {
                        $validator->errors()->add('layanan_id', 'Layanan tidak sesuai dengan RME.');
                        break;
                    }
                }
            }

            $validKeys = array_column($rows, 'form_key');
            foreach (array_unique(array_merge(array_keys($materialsByKey), $materialGroupKeys)) as $key) {
                if (! in_array((string) $key, $validKeys, true)) {
                    $validator->errors()->add('layanan_materials', 'Bahan harus terhubung dengan layanan pada RME ini.');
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

        return collect($rows)->map(function ($row) use ($itemMap, $existingMap, $materialsByKey, $materialGroupKeys) {
            $existing = ! empty($row['id']) ? $existingMap->get((int) $row['id']) : null;
            $item = $itemMap->get($row['item_id']);
            $materials = array_map(
                fn ($material) => is_array($material) ? $material + ['_service_form_key' => $row['form_key']] : $material,
                array_values($materialsByKey[$row['form_key']] ?? [])
            );

            if (! $item && $existing && ! $existing->id_item) {
                return [
                    'id' => $existing->id,
                    'form_key' => $row['form_key'],
                    'item_id' => null,
                    'jenis' => $row['jenis'],
                    'nama' => $existing->nama_layanan,
                    'qty' => (int) $row['qty'],
                    'tarif' => (int) $existing->tarif,
                    'kode_akun_pendapatan' => $existing->kode_akun_pendapatan_snapshot,
                    'catatan' => $row['catatan'],
                    'materials' => $materials,
                    'has_materials' => in_array($row['form_key'], $materialGroupKeys, true),
                ];
            }

            if (! $item) {
                throw \Illuminate\Validation\ValidationException::withMessages(['layanan_item_id' => 'Pilih layanan jasa yang aktif.']);
            }

            return [
                'id' => $row['id'],
                'form_key' => $row['form_key'],
                'item_id' => $item->id_item,
                'jenis' => $row['jenis'],
                'nama' => $item->nama_item,
                'qty' => (int) $row['qty'],
                'tarif' => (int) $item->harga_default,
                'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                'catatan' => $row['catatan'],
                'materials' => $materials,
                'has_materials' => in_array($row['form_key'], $materialGroupKeys, true),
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
