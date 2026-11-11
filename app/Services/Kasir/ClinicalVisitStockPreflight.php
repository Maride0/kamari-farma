<?php

namespace App\Services\Kasir;

use App\Models\EResep;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\PosBillingExclusion;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use RuntimeException;

/** Read-only planning under the A1 source/cart lock. No stock reservation or deduction. */
class ClinicalVisitStockPreflight
{
    public function __construct(private PosCartService $cart) {}

    public function check(TransaksiPenjualan $trx, Rme $rme): void
    {
        $rme->load('layanan.materials');
        $rx = EResep::with(['items', 'racikans.ingredients'])->where('id_rme', $rme->id_rme)
            ->orderByDesc('id_eresep')->first();
        $rx = $rx?->status_eresep === 'final' ? $rx : null;
        $details = $trx->detailTransaksis()->get();
        $materials = $rme->layanan->flatMap->materials;
        if ($trx->id_rme === $rme->id_rme) {
            $excludedServiceIds = $trx->billingExclusions()
                ->where('source_type', PosBillingExclusion::RME_SERVICE)
                ->pluck('source_id')->map(fn ($id) => (int) $id);
            $materials = $materials->whereNotIn('rme_layanan_id', $excludedServiceIds);
        }
        $ingredients = $rx?->racikans->flatMap->ingredients ?? collect();
        $ids = $details->pluck('id_item')->merge($materials->pluck('id_item'))
            ->merge($ingredients->pluck('id_item'))->merge($rx?->items->pluck('id_item') ?? [])
            ->merge($rme->layanan->pluck('id_item'));
        if ($rx?->racikans->isNotEmpty()) {
            $ids->push(RacikanPosComponentService::PACKAGING_ITEM_ID, RacikanPosComponentService::FEE_ITEM_ID);
        }
        $items = Item::whereIn('id_item', $ids->filter()->unique())->orderBy('id_item')->lockForUpdate()->get()->keyBy('id_item');
        $units = ItemUnit::with('satuan')->whereIn('id_item', $items->keys())->orderBy('id')->lockForUpdate()->get()->groupBy('id_item');
        foreach ($items as $item) {
            $item->setRelation('itemUnits', $units->get($item->id_item, collect()));
        }
        $demand = [];
        $add = function (Item $item, int $qty) use (&$demand) {
            $demand[$item->id_item] = ($demand[$item->id_item] ?? 0) + $qty;
        };
        $get = function ($id) use ($items): Item {
            $item = $items->get($id);
            if (! $item) {
                throw new RuntimeException('Data barang kunjungan belum lengkap. Periksa master barang sebelum mencoba kembali.');
            }

            return $item;
        };
        foreach ($details as $detail) {
            $item = $get($detail->id_item);
            if ($detail->racikan_component_type === 'fee') {
                continue;
            }
            if ($detail->rme_layanan_id) {
                continue;
            } // Re-synchronized service parents are not inventory.
            if ($detail->rme_layanan_material_id || in_array($detail->racikan_component_type, ['ingredient', 'packaging'], true)
                || ! $this->cart->isServiceItem($item)) {
                $add($item, $this->cart->stockBaseQty($detail, $item));
            }
        }
        foreach ($rme->layanan as $service) {
            if (! $service->id_item || $service->qty < 1 || $service->tarif < 1 || $get($service->id_item)->tipe_item !== 'jasa') {
                throw new RuntimeException('Data layanan kunjungan belum lengkap. Periksa layanan dan master jasa sebelum mencoba kembali.');
            }
        }
        if ($rx) {
            $billing = app(PrescriptionBillingQuantityService::class);
            foreach ($rx->items as $source) {
                $legacy = $rx->items->where('id_item', $source->id_item)->count() === 1
                    && $details->contains(fn ($detail) => $detail->source === 'eresep'
                        && $detail->eresep_item_id === null && $detail->id_item === $source->id_item);
                if ($billing->excluded($trx, (int) $source->id) || $details->contains('eresep_item_id', $source->id) || $legacy) {
                    continue;
                }
                $item = $get($source->id_item);
                if (! $this->cart->isServiceItem($item)) {
                    $info = $billing->resolve($trx, $source);
                    $add($item, $this->cart->toBaseQty($info['qty'], $info['factor_to_base']));
                }
            }
        }
        $unresolved = [];
        $states = $trx->racikanPosGroups()->get()->keyBy('e_resep_racikan_id');
        foreach ($rx?->racikans ?? [] as $group) {
            $state = $states->get($group->id_racikan);
            $wasPurchased = $details->whereIn('e_resep_racikan_ingredient_id', $group->ingredients->modelKeys())->isNotEmpty();
            if ($state?->is_removed || (! $state && $trx->racikan_pos_resolved_at && ! $wasPurchased)) {
                continue;
            }
            foreach ($group->ingredients as $ingredient) {
                if ($details->contains('e_resep_racikan_ingredient_id', $ingredient->id)) {
                    continue;
                }
                $ingredient->setRelation('racikan', $group);
                $item = $get($ingredient->id_item);
                $resolution = app(RacikanIngredientImportService::class)->plannedResolution($item, $ingredient);
                if (! $resolution) {
                    $unresolved[] = $item->nama_item;

                    continue;
                }
                $add($item, $this->cart->toBaseQty($resolution['qty'], $resolution['unit']['factor_to_base']));
            }
            if (! $details->contains(fn ($d) => $d->racikan_component_type === 'packaging' && $d->e_resep_racikan_id === $group->id_racikan)) {
                $packaging = app(RacikanPosComponentService::class)->plannedPackaging($group);
                if ($packaging) {
                    $add($packaging['item'], $packaging['qty']);
                } // Existing rule: LEMBAR ×1.
            }
        }
        foreach ($materials as $source) {
            if ($details->contains('rme_layanan_material_id', $source->id)) {
                continue;
            }
            $item = $get($source->id_item);
            $resolution = app(RmeMaterialImportService::class)->automatic($source, $item);
            if (! $resolution) {
                $unresolved[] = $item->nama_item;

                continue;
            }
            $add($item, $this->cart->toBaseQty($resolution['qty'], $resolution['unit']['factor_to_base']));
        }
        $shortages = [];
        foreach ($demand as $id => $qty) {
            $item = $get($id);
            if ($qty <= $item->stok) {
                continue;
            }
            $bases = $item->itemUnits->where('factor_to_base', 1);
            $unit = strtoupper((string) ($bases->count() === 1 ? $bases->first()->satuan?->kode : $item->satuan));
            $unit = $unit ?: 'UNIT';
            $shortages[] = $item->nama_item.' — dibutuhkan '.$qty.' '.$unit.', tersedia '.$item->stok.' '.$unit;
        }
        if ($shortages) {
            throw new RuntimeException("Stok tidak mencukupi untuk memproses kunjungan ini.\n".implode("\n", $shortages));
        }
        if ($unresolved) {
            throw new RuntimeException('Satuan tagihan belum dapat ditentukan untuk: '.implode(', ', array_unique($unresolved)).'. Periksa pemetaan satuan atau selesaikan pilihan satuan sebelum mengimpor seluruh kunjungan.');
        }
    }
}
