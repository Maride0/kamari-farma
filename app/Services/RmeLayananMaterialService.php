<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Item;
use App\Models\RmeLayanan;
use App\Models\RmeLayananMaterial;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RmeLayananMaterialService
{
    public const DISCRETE_MATERIAL_UNIT_CODES = [
        'ampul', 'blister', 'botol', 'box', 'kaplet', 'kapsul', 'lembar',
        'pasang', 'pcs', 'sachet', 'strip', 'tablet', 'tube', 'unit', 'vial',
    ];

    public static function isDiscreteUnit(?string $unitCode): bool
    {
        return in_array(mb_strtolower(trim((string) $unitCode)), self::DISCRETE_MATERIAL_UNIT_CODES, true);
    }

    /**
     * Atomically replace the clinical material collection for one service.
     * The empty collection is valid: not every service consumes materials.
     */
    public function replaceMaterials(RmeLayanan $layanan, Dokter $dokter, array $rows): array
    {
        return DB::transaction(function () use ($layanan, $dokter, $rows) {
            $layanan = $this->lockEditableService((int) $layanan->getKey(), $dokter);
            $this->traceRawQuantities($layanan, $rows);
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

                $quantityUnit = $item?->materialUnitCode() ?? $historical?->satuan_snapshot;
                $isUnchangedLegacyQuantity = $historical
                    && number_format((float) $historical->qty, 3, '.', '') === $row['qty'];
                if (self::isDiscreteUnit($quantityUnit)
                    && ! preg_match('/^\d+\.000$/D', $row['qty'])
                    && ! $isUnchangedLegacyQuantity) {
                    $this->traceQuantity('rejected_discrete_fraction', $layanan, $row, $quantityUnit);
                    throw ValidationException::withMessages([
                        "materials.{$index}.qty" => 'Jumlah bahan dengan satuan '.strtoupper($quantityUnit).' harus berupa bilangan bulat.',
                    ]);
                }

                $this->traceQuantity('normalized', $layanan, $row, $quantityUnit);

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
            $traceRows = $normalized;
            foreach ($normalized as &$row) {
                unset($row['_raw_qty'], $row['_service_form_key']);
                $layanan->materials()->create($row + ['rme_layanan_id' => $layanan->id]);
            }
            unset($row);

            $persisted = $layanan->materials()->orderBy('urutan')->orderBy('id')->get();
            foreach ($persisted as $index => $material) {
                $trace = $traceRows[$index] ?? [];
                $this->traceQuantity('persisted', $layanan, [
                    'id_item' => $material->id_item,
                    'qty' => $material->qty,
                    '_raw_qty' => $trace['_raw_qty'] ?? null,
                    '_service_form_key' => $trace['_service_form_key'] ?? null,
                ], $material->satuan_snapshot);
            }

            return $persisted->all();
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
                '_raw_qty' => $quantityString,
                '_service_form_key' => isset($row['_service_form_key']) ? (string) $row['_service_form_key'] : null,
            ];
        }

        return $normalized;
    }

    private function traceRawQuantities(RmeLayanan $layanan, array $rows): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        foreach ($rows as $row) {
            $this->traceQuantity('raw_request', $layanan, [
                'id_item' => isset($row['id_item']) && is_scalar($row['id_item']) ? (string) $row['id_item'] : null,
                '_raw_qty' => isset($row['qty']) && is_scalar($row['qty']) ? (string) $row['qty'] : null,
                '_service_form_key' => isset($row['_service_form_key']) ? (string) $row['_service_form_key'] : null,
            ], null);
        }
    }

    private function traceQuantity(string $stage, RmeLayanan $layanan, array $row, ?string $unitCode): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        Log::debug('RME material quantity trace: '.$stage, [
            'rme_id' => $layanan->id_rme,
            'service_form_key' => $row['_service_form_key'] ?? null,
            'material_item_id' => $row['id_item'] ?? null,
            'raw_qty' => $row['_raw_qty'] ?? null,
            'normalized_qty' => $stage === 'raw_request' ? null : ($row['qty'] ?? null),
            'unit_code' => $unitCode,
            'result' => $stage,
        ]);
    }
}
