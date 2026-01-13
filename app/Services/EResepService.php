<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Rme;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class EResepService
{
    public function createFromFinalRme(Rme $rme, Dokter $dokter): EResep
    {
        return DB::transaction(function () use ($rme, $dokter) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureDoctorOwnsRme($rme, $dokter);

            if ($rme->status_rme !== 'final') {
                throw new RuntimeException('RME belum final, e-Resep tidak bisa dibuat.');
            }

            $existing = $rme->eResep()->first();
            if ($existing) {
                if (! $existing->id_pasien && $rme->id_pasien) {
                    $existing->id_pasien = $rme->id_pasien;
                    $existing->save();
                }
                return $existing->refresh();
            }

            $eresep = new EResep([
                'id_eresep' => $this->generateId('ERSP'),
                'id_rme' => $rme->id_rme,
                'id_pasien' => $rme->id_pasien,
                'tgl_eresep' => now()->toDateString(),
                'status_eresep' => 'draft',
            ]);
            $eresep->save();

            return $eresep->refresh();
        });
    }

    public function updateDraft(EResep $eresep, Dokter $dokter, array $headerPayload, ?array $itemsPayload): EResep
    {
        return DB::transaction(function () use ($eresep, $dokter, $headerPayload, $itemsPayload) {
            $eresep = EResep::whereKey($eresep->getKey())->lockForUpdate()->firstOrFail();
            $rme = $eresep->rme()->firstOrFail();

            $this->ensureDoctorOwnsRme($rme, $dokter);

            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final, tidak bisa diubah.');
            }

            $eresep->fill([
                'tgl_eresep' => $headerPayload['tgl_eresep'] ?? $eresep->tgl_eresep,
                'catatan' => $headerPayload['catatan'] ?? $eresep->catatan,
            ]);
            $eresep->save();

            if (is_array($itemsPayload)) {
                $existing = $eresep->items()->get()->keyBy('id_item');
                $incomingIds = [];

                foreach ($itemsPayload as $payload) {
                    $itemId = $payload['id_item'] ?? null;
                    if (! $itemId) {
                        continue;
                    }
                    $incomingIds[] = $itemId;

                    $item = Item::whereKey($itemId)->firstOrFail();

                    $data = [
                        'id_eresep' => $eresep->id_eresep,
                        'id_item' => $itemId,
                        'nama_item_snapshot' => $item->nama_item,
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

            return $eresep->refresh();
        });
    }

    public function finalize(EResep $eresep, Dokter $dokter): EResep
    {
        return DB::transaction(function () use ($eresep, $dokter) {
            $eresep = EResep::whereKey($eresep->getKey())->lockForUpdate()->firstOrFail();
            $rme = $eresep->rme()->firstOrFail();

            $this->ensureDoctorOwnsRme($rme, $dokter);

            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final.');
            }

            if ($eresep->items()->count() < 1) {
                throw new RuntimeException('e-Resep harus memiliki minimal 1 item.');
            }

            $eresep->status_eresep = 'final';
            $eresep->save();

            return $eresep->refresh();
        });
    }

    private function ensureDoctorOwnsRme(Rme $rme, Dokter $dokter): void
    {
        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            throw new RuntimeException('Akses dokter tidak sesuai.');
        }
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }
}
