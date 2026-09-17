<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Pasien;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ExternalEresepController extends Controller
{
    public function create(): View
    {
        $pasiens = Pasien::orderBy('nama_pasien')->get();

        return view('kasir.eresep_external_form', [
            'mode' => 'create',
            'pasiens' => $pasiens,
            'eresep' => null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $payload = $this->validatePayload($request, true);

        $eresep = DB::transaction(function () use ($payload) {
            $eresep = new EResep([
                'id_eresep' => $this->generateId('EREX'),
                'id_rme' => null,
                'id_pasien' => $payload['id_pasien'],
                'tgl_eresep' => $payload['tgl_eresep'] ?? now()->toDateString(),
                'catatan' => $payload['catatan'] ?? null,
                'diagnosis_text' => $payload['diagnosis_text'] ?? null,
                'notes' => $payload['notes'] ?? null,
                'source' => 'external',
                'external_doctor_name' => $payload['external_doctor_name'] ?? null,
                'external_doctor_sip' => $payload['external_doctor_sip'] ?? null,
                'external_clinic_name' => $payload['external_clinic_name'] ?? null,
                'status_eresep' => 'draft',
            ]);
            $eresep->save();

            $this->syncItems($eresep, $payload['items'] ?? []);

            return $eresep->refresh();
        });

        return redirect()
            ->route('kasir.eresep.external.show', $eresep)
            ->with('success', 'Resep eksternal dibuat.');
    }

    public function show(EResep $eresep): View
    {
        $this->ensureExternal($eresep);

        $eresep->load('items.item', 'pasien');
        $pasiens = Pasien::orderBy('nama_pasien')->get();

        return view('kasir.eresep_external_form', [
            'mode' => 'edit',
            'pasiens' => $pasiens,
            'eresep' => $eresep,
        ]);
    }

    public function update(Request $request, EResep $eresep): RedirectResponse
    {
        $this->ensureExternal($eresep);

        if ($eresep->isFinal()) {
            return back()->withErrors(['eresep' => 'Resep sudah final, tidak bisa diubah.']);
        }

        $payload = $this->validatePayload($request, false);

        $eresep = DB::transaction(function () use ($eresep, $payload) {
            $eresep->fill([
                'id_pasien' => $payload['id_pasien'],
                'tgl_eresep' => $payload['tgl_eresep'] ?? $eresep->tgl_eresep,
                'catatan' => $payload['catatan'] ?? null,
                'diagnosis_text' => $payload['diagnosis_text'] ?? null,
                'notes' => $payload['notes'] ?? null,
                'external_doctor_name' => $payload['external_doctor_name'] ?? null,
                'external_doctor_sip' => $payload['external_doctor_sip'] ?? null,
                'external_clinic_name' => $payload['external_clinic_name'] ?? null,
            ]);
            $eresep->save();

            $this->syncItems($eresep, $payload['items'] ?? []);

            return $eresep->refresh();
        });

        return redirect()
            ->route('kasir.eresep.external.show', $eresep)
            ->with('success', 'Resep eksternal tersimpan.');
    }

    public function finalize(EResep $eresep): RedirectResponse
    {
        $this->ensureExternal($eresep);

        if ($eresep->isFinal()) {
            return back()->with('success', 'Resep sudah final.');
        }

        if ($eresep->items()->count() < 1) {
            return back()->withErrors(['eresep' => 'Resep harus memiliki minimal 1 item.']);
        }

        $eresep->status_eresep = 'final';
        $eresep->save();

        return back()->with('success', 'Resep eksternal difinalkan.');
    }

    private function validatePayload(Request $request, bool $requireItems): array
    {
        return $request->validate([
            'id_pasien' => ['required', 'string', 'exists:pasiens,id_pasien'],
            'tgl_eresep' => ['nullable', 'date'],
            'external_doctor_name' => ['nullable', 'string', 'max:150'],
            'external_doctor_sip' => ['nullable', 'string', 'max:100'],
            'external_clinic_name' => ['nullable', 'string', 'max:150'],
            'diagnosis_text' => ['nullable', 'string'],
            'catatan' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'items' => [$requireItems ? 'required' : 'nullable', 'array'],
            'items.*.id_item' => ['required_with:items', 'string', 'exists:items,id_item'],
            'items.*.qty' => ['required_with:items', 'integer', 'min:1'],
            'items.*.dosis' => ['nullable', 'string', 'max:50'],
            'items.*.aturan_pakai' => ['nullable', 'string', 'max:150'],
            'items.*.catatan_item' => ['nullable', 'string'],
        ]);
    }

    private function syncItems(EResep $eresep, array $itemsPayload): void
    {
        $existing = $eresep->items()->get()->keyBy('id_item');
        $incomingIds = [];

        foreach ($itemsPayload as $payload) {
            $itemId = $payload['id_item'];
            $incomingIds[] = $itemId;

            $item = Item::whereKey($itemId)->firstOrFail();

            $data = [
                'id_eresep' => $eresep->id_eresep,
                'id_item' => $itemId,
                'nama_item_snapshot' => $item->nama_item,
                'satuan_snapshot' => $item->prescriptionUnitCode(),
                'qty' => (int) $payload['qty'],
                'dosis' => $payload['dosis'] ?? null,
                'aturan_pakai' => $payload['aturan_pakai'] ?? null,
                'catatan_item' => $payload['catatan_item'] ?? null,
            ];

            if ($existing->has($itemId)) {
                $existing->get($itemId)->update($data);
            } else {
                EResepItem::create($data);
            }
        }

        if ($incomingIds !== []) {
            $eresep->items()->whereNotIn('id_item', $incomingIds)->delete();
        } else {
            $eresep->items()->delete();
        }
    }

    private function ensureExternal(EResep $eresep): void
    {
        if (! $eresep->isExternal()) {
            abort(404);
        }
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }
}
