<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Item;
use App\Models\RmeLayanan;
use App\Models\RmeLayananMaterial;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RmeLayananMaterialService
{
    /**
     * Atomically replace the clinical material collection for one service.
     * The empty collection is valid: not every service consumes materials.
     */
    public function replaceMaterials(RmeLayanan $layanan, Dokter $dokter, array $rows): array
    {
        return DB::transaction(function () use ($layanan, $dokter, $rows) {
            $layanan = $this->lockEditableService((int) $layanan->getKey(), $dokter);
            $normalized = $this->normalizeRows($rows);

            $itemIds = array_values(array_unique(array_column($normalized, 'id_item')));
            $items = Item::query()
                ->whereIn('id_item', $itemIds)
                ->where('is_active', true)
                ->where('tipe_item', 'lainnya')
                ->with('itemUnits.satuan')
                ->get(['id_item', 'nama_item'])
                ->keyBy('id_item');
            $existingMaterials = $layanan->materials()
                ->whereIn('id_item', $itemIds)
                ->get()
                ->groupBy('id_item');

            foreach ($normalized as $index => &$row) {
                $item = $items->get($row['id_item']);
                $historical = $existingMaterials->get($row['id_item'])?->first();
                if (! $item && ! $historical) {
                    throw ValidationException::withMessages([
                        "materials.{$index}.id_item" => 'Bahan/alat habis pakai harus berupa barang aktif (tipe lainnya).',
                    ]);
                }

                // Existing legacy rows (for example, a historical obat row)
                // remain editable/readable without being silently rewritten by
                // the tightened classifier. New selections must be lainnya.
                if ($historical) {
                    // Re-saving an existing row must not rewrite its historical
                    // unit snapshot merely because the Item master changed.
                    $row['nama_item_snapshot'] = $historical->nama_item_snapshot;
                    $row['satuan_snapshot'] = $historical->satuan_snapshot;
                } else {
                    $unit = $item?->materialUnitCode();
                    if ($unit === null) {
                        throw ValidationException::withMessages([
                            "materials.{$index}.id_item" => 'Bahan/alat habis pakai belum memiliki Satuan Utama yang valid pada master Item.',
                        ]);
                    }

                    $row['nama_item_snapshot'] = $item->nama_item;
                    $row['satuan_snapshot'] = $unit;
                }
                $row['urutan'] = $index + 1;
            }
            unset($row);

            // Delete only this service's children after every new row has been
            // validated, so invalid input cannot leave a partial collection.
            $layanan->materials()->delete();
            foreach ($normalized as $row) {
                $layanan->materials()->create($row + ['rme_layanan_id' => $layanan->id]);
            }

            return $layanan->materials()->orderBy('urutan')->orderBy('id')->get()->all();
        });
    }

    public function delete(RmeLayananMaterial $material, Dokter $dokter): void
    {
        DB::transaction(function () use ($material, $dokter) {
            $reference = RmeLayananMaterial::whereKey($material->getKey())->firstOrFail();
            $layanan = $this->lockEditableService($reference->rme_layanan_id, $dokter);
            $material = RmeLayananMaterial::whereKey($reference->getKey())
                ->where('rme_layanan_id', $layanan->id)
                ->lockForUpdate()
                ->firstOrFail();
            $material->delete();
        });
    }

    private function lockEditableService(int $serviceId, Dokter $dokter): RmeLayanan
    {
        $reference = RmeLayanan::whereKey($serviceId)->firstOrFail();
        $rme = \App\Models\Rme::whereKey($reference->id_rme)->lockForUpdate()->first();
        $locked = RmeLayanan::whereKey($serviceId)->lockForUpdate()->firstOrFail();

        if (! $rme || $locked->id_rme !== $rme->id_rme || $rme->status_rme !== \App\Models\Rme::STATUS_CLAIMED) {
            throw ValidationException::withMessages([
                'materials' => 'Material hanya dapat diubah saat pemeriksaan sedang berlangsung.',
            ]);
        }

        if (! $rme->id_dokter || $rme->id_dokter !== $dokter->id_dokter) {
            throw ValidationException::withMessages([
                'materials' => 'Material layanan ini bukan milik dokter tersebut.',
            ]);
        }

        return $locked;
    }

    private function normalizeRows(array $rows): array
    {
        $normalized = [];
        foreach (array_values($rows) as $index => $row) {
            $itemId = trim((string) ($row['id_item'] ?? ''));
            $quantity = $row['qty'] ?? null;
            $quantityString = trim((string) $quantity);

            if ($itemId === '') {
                throw ValidationException::withMessages([
                    "materials.{$index}.id_item" => 'Material wajib dipilih.',
                ]);
            }
            if (! preg_match('/^\d+(?:\.\d{1,3})?$/', $quantityString)
                || (float) $quantity <= 0
                || (float) $quantity > 999999999.999) {
                throw ValidationException::withMessages([
                    "materials.{$index}.qty" => 'Jumlah material harus lebih besar dari 0 dan tidak melebihi batas yang didukung.',
                ]);
            }

            $normalized[] = [
                'id_item' => $itemId,
                'qty' => number_format((float) $quantity, 3, '.', ''),
                'catatan' => array_key_exists('catatan', $row) && $row['catatan'] !== null
                    ? trim((string) $row['catatan'])
                    : null,
            ];
        }

        return $normalized;
    }
}
