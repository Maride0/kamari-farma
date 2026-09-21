<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class EResepService
{
    public function deleteDrafts(array $ids, Dokter $dokter): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => trim((string) $id), $ids),
            static fn (string $id) => $id !== ''
        )));
        sort($ids, SORT_STRING);

        if ($ids === []) {
            throw new RuntimeException('Pilih minimal 1 e-Resep.');
        }

        return DB::transaction(function () use ($ids, $dokter) {
            $ereceps = EResep::query()
                ->whereIn('id_eresep', $ids)
                ->orderBy('id_eresep')
                ->lockForUpdate()
                ->get();

            if ($ereceps->count() !== count($ids)) {
                throw new RuntimeException('Sebagian e-Resep tidak ditemukan. Tidak ada data yang dihapus.');
            }

            $rmeIds = $ereceps->pluck('id_rme')
                ->filter()
                ->unique()
                ->sort()
                ->values();
            $rmes = Rme::query()
                ->whereIn('id_rme', $rmeIds)
                ->orderBy('id_rme')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_rme');

            foreach ($ereceps as $eresep) {
                $rme = $eresep->id_rme ? $rmes->get($eresep->id_rme) : null;

                if (! $rme) {
                    throw new RuntimeException('e-Resep tanpa RME tidak dapat dihapus.');
                }

                $this->ensureDoctorOwnsRme($rme, $dokter);

                if ($eresep->status_eresep !== 'draft') {
                    throw new RuntimeException('e-Resep final tidak dapat dihapus.');
                }

                $this->ensureRmeAllowsPrescriptionChanges($rme);

                if (TransaksiPenjualan::where('id_eresep', $eresep->id_eresep)->exists()) {
                    throw new RuntimeException('e-Resep tidak dapat dihapus karena sudah terhubung ke transaksi penjualan.');
                }

                if (DetailTransaksi::whereIn(
                    'eresep_item_id',
                    $eresep->items()->select('id')
                )->exists()) {
                    throw new RuntimeException('e-Resep tidak dapat dihapus karena itemnya sudah terhubung ke transaksi penjualan.');
                }
            }

            foreach ($ereceps as $eresep) {
                $eresep->delete();
            }

            return $ereceps->count();
        });
    }

    public function createFromFinalRme(Rme $rme, Dokter $dokter): EResep
    {
        return DB::transaction(function () use ($rme, $dokter) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureDoctorOwnsRme($rme, $dokter);

            $existing = $rme->eResep()->first();
            if ($existing) {
                if ($existing->status_eresep === 'final') {
                    return $existing->refresh();
                }

                $this->ensureRmeAllowsPrescriptionChanges($rme);
                if (! $existing->id_pasien && $rme->id_pasien) {
                    $existing->id_pasien = $rme->id_pasien;
                    $existing->save();
                }
                return $existing->refresh();
            }

            $this->ensureRmeAllowsPrescriptionChanges($rme);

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
            $this->ensureRmeAllowsPrescriptionChanges($rme);

            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final, tidak bisa diubah.');
            }

            $eresep->fill([
                'tgl_eresep' => $headerPayload['tgl_eresep'] ?? $eresep->tgl_eresep,
                'catatan' => $headerPayload['catatan'] ?? $eresep->catatan,
            ]);
            $eresep->save();

            if (is_array($itemsPayload)) {
                $existing = $eresep->items()->get()->keyBy('id');
                $incomingIds = [];

                foreach ($itemsPayload as $payload) {
                    $rowId = $payload['id'] ?? null;
                    $itemId = $payload['id_item'] ?? null;
                    if (! $itemId) {
                        continue;
                    }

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

                    if ($rowId && $existing->has($rowId)) {
                        $existing->get($rowId)->update($data);
                        $incomingIds[] = $rowId;
                    } else {
                        $created = EResepItem::create($data);
                        $incomingIds[] = $created->getKey();
                    }
                }

                if ($incomingIds !== []) {
                    $eresep->items()->whereNotIn('id', $incomingIds)->delete();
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
            $this->ensureRmeAllowsPrescriptionChanges($rme);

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
        if (! $rme->id_dokter || $rme->id_dokter !== $dokter->id_dokter) {
            throw new AuthorizationException('e-Resep bukan milik dokter ini.');
        }
    }

    private function ensureRmeAllowsPrescriptionChanges(Rme $rme): void
    {
        if ($rme->status_rme !== Rme::STATUS_CLAIMED) {
            throw new RuntimeException('RME harus sudah diklaim dokter sebelum e-Resep dapat dibuat atau diubah.');
        }
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }
}
