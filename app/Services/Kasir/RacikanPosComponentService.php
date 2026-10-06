<?php

namespace App\Services\Kasir;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\RacikanPosGroup;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Services\TransactionIdentityService;
use App\Services\TransactionTotalService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RacikanPosComponentService
{
    public const FEE_ITEM_ID = 'JSA010';

    public const PACKAGING_ITEM_ID = 'ITM005';

    public function __construct(private PosCartService $cart) {}

    /** Called under the transaction lock by ingredient import. Never writes clinical records. */
    public function selectGroups(TransaksiPenjualan $trx, Collection $groups): Collection
    {
        return DB::transaction(function () use ($trx, $groups) {
            $trx = $this->lockEditable($trx);
            $oldMarker = $trx->racikan_pos_resolved_at !== null;
            foreach ($groups as $group) {
                $group = EResepRacikan::with('eresep')->whereKey($group->id_racikan)->lockForUpdate()->firstOrFail();
                if ($group->id_eresep !== $trx->id_eresep || $group->eresep?->status_eresep !== 'final') {
                    throw new RuntimeException('Seleksi racikan tidak sesuai dengan resep final transaksi.');
                }
                $purchased = $trx->detailTransaksis()->whereHas('racikanIngredient', fn ($q) => $q->where('id_racikan', $group->id_racikan))->exists();
                RacikanPosGroup::firstOrCreate([
                    'id_transaksi' => $trx->id_transaksi, 'e_resep_racikan_id' => $group->id_racikan,
                ], [
                    // Preserve R2's deliberately removed groups and closed ingredient import.
                    'is_removed' => $oldMarker && ! $purchased,
                    'ingredients_resolved_at' => $oldMarker ? $trx->racikan_pos_resolved_at : null,
                ]);
            }

            return $trx->racikanPosGroups()->lockForUpdate()->get()->keyBy('e_resep_racikan_id');
        });
    }

    public function synchronize(TransaksiPenjualan $transaction): TransaksiPenjualan
    {
        return DB::transaction(function () use ($transaction) {
            $trx = $this->lockEditable($transaction);
            $this->synchronizeLocked($trx);

            return $trx;
        });
    }

    /** All callers hold the sales transaction lock; the fee unique key remains authoritative. */
    private function synchronizeLocked(TransaksiPenjualan $trx): void
    {
        $details = $this->details($trx);
        $purchased = $this->purchasedGroups($trx, $details);
        $states = $trx->racikanPosGroups()->with('racikan.ingredients')->lockForUpdate()->get();
        foreach ($states as $state) {
            if ($state->is_removed) {
                continue;
            }
            $ids = $state->racikan->ingredients->modelKeys();
            $present = $details->where('racikan_component_type', 'ingredient')->pluck('e_resep_racikan_ingredient_id')->all();
            if ($ids !== [] && array_diff($ids, $present) === [] && ! $state->ingredients_resolved_at) {
                $state->ingredients_resolved_at = now();
                $state->save();
            }
            if (in_array($state->e_resep_racikan_id, $purchased, true) && $state->packaging_required === null) {
                $automatic = $this->automaticPackaging($state->racikan);
                if ($automatic !== null) {
                    $this->writePackaging($trx, $state, $automatic['item'], $automatic['unit_id'], $automatic['qty'], 'automatic');
                }
            }
        }

        $fees = $trx->detailTransaksis()->where('racikan_component_type', 'fee')->get();
        if ($purchased === []) {
            $trx->detailTransaksis()->where('racikan_component_type', 'fee')->delete();
        } elseif ($fees->isEmpty()) {
            $item = Item::with('akunPendapatan')->whereKey(self::FEE_ITEM_ID)->lockForUpdate()->first();
            if (! $item || ! $item->is_active || $item->tipe_item !== 'jasa' || $item->harga_default <= 0) {
                throw new RuntimeException('Konfigurasikan harga Jasa Racik pada master Item sebelum impor racikan.');
            }
            $item->setRelation('itemUnits', $item->itemUnits()->with('satuan')->orderBy('id')->lockForUpdate()->get());
            app(\App\Services\RacikanReadinessService::class)->assertFeeConfigured($item);
            $this->assertRevenue($item);
            $info = $this->cart->defaultUnitInfo($item);
            DetailTransaksi::create([
                'id_transaksi' => $trx->id_transaksi, 'id_item' => self::FEE_ITEM_ID,
                'racikan_component_type' => 'fee', 'source' => 'eresep',
                'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => $info['unit'],
                'qty' => 1, 'harga_satuan' => $item->harga_default, 'subtotal' => $item->harga_default,
                'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                'item_type_snapshot' => 'jasa', 'billing_resolution' => 'automatic',
            ]);
        }

        $trx->unsetRelation('detailTransaksis');
        $complete = $this->isComplete($trx);
        $trx->racikan_pos_resolved_at = $complete ? ($trx->racikan_pos_resolved_at ?? now()) : null;
        $totals = app(TransactionTotalService::class)->calculate($trx);
        $trx->subtotal = $totals['subtotal'];
        $trx->total = $totals['total'];
        $trx->save();
    }

    /** A packaging resolution explicitly replaces this group's previous choice. */
    public function resolvePackaging(TransaksiPenjualan $transaction, string $groupId, array $choice): void
    {
        DB::transaction(function () use ($transaction, $groupId, $choice) {
            $trx = $this->lockEditable($transaction, [$choice['id_item'] ?? null]);
            $group = $this->clinicalGroup($trx, $groupId);
            $purchased = $this->purchasedGroups($trx, $this->details($trx));
            if (! in_array($groupId, $purchased, true)) {
                throw new RuntimeException('Kemasan memerlukan bahan racikan yang sudah dibeli.');
            }
            $state = $this->selectGroups($trx, collect([$group]))->get($groupId);
            if ($state->is_removed) {
                throw new RuntimeException('Racikan sudah dihapus dari pembelian.');
            }
            if (isset($choice['expected_packaging'])
                && ! hash_equals($this->packagingToken($trx, $groupId), $choice['expected_packaging'])) {
                // An identical replay can reuse the current row; conflicting stale choices cannot replace it.
                $existing = $trx->detailTransaksis()->where('racikan_component_type', 'packaging')->where('e_resep_racikan_id', $groupId)->first();
                $unit = ItemUnit::with('satuan')->find($choice['item_unit_id'] ?? null);
                $identical = ($choice['mode'] ?? '') === 'none' && $state->packaging_required === false;
                $identical = $identical || (($choice['mode'] ?? '') === 'manual' && $existing
                    && $existing->id_item === ($choice['id_item'] ?? null)
                    && $existing->qty === (int) ($choice['qty'] ?? 0)
                    && $unit?->id_item === $existing->id_item
                    && strtolower(trim((string) $unit?->satuan?->kode)) === $existing->satuan_snapshot);
                if (! $identical) {
                    throw new RuntimeException('Pilihan kemasan sudah berubah. Muat ulang transaksi sebelum memperbarui kemasan.');
                }

                return;
            }
            $mode = $choice['mode'] ?? '';
            if ($mode === 'none') {
                $trx->detailTransaksis()->where('racikan_component_type', 'packaging')->where('e_resep_racikan_id', $groupId)->delete();
                $state->update(['packaging_required' => false, 'packaging_resolved_at' => now()]);
            } elseif ($mode === 'automatic') {
                $automatic = $this->automaticPackaging($group);
                if ($automatic === null) {
                    throw new RuntimeException('Pemetaan kemasan otomatis belum terverifikasi. Pilih kemasan dan jumlah secara manual.');
                }
                $this->writePackaging($trx, $state, $automatic['item'], $automatic['unit_id'], $automatic['qty'], 'automatic');
            } elseif ($mode === 'manual') {
                $item = Item::whereKey($choice['id_item'] ?? '')->lockForUpdate()->first();
                if (! $item) {
                    throw new RuntimeException('Item kemasan tidak ditemukan.');
                }
                $this->writePackaging($trx, $state, $item, $choice['item_unit_id'] ?? null, $choice['qty'] ?? null, 'manual');
            } else {
                throw ValidationException::withMessages(['racikan' => 'Pilih resolusi kemasan yang valid.']);
            }
            $this->synchronizeLocked($trx);
        });
    }

    /** Read-only optimistic token; no timestamp precision or schema dependency. */
    public function packagingToken(TransaksiPenjualan $trx, string $groupId): string
    {
        $state = $trx->racikanPosGroups()->where('e_resep_racikan_id', $groupId)->first();
        $rows = $trx->detailTransaksis()->where('racikan_component_type', 'packaging')
            ->where('e_resep_racikan_id', $groupId)->orderBy('id_detail')
            ->get(['id_detail', 'id_item', 'qty', 'satuan_snapshot', 'stock_factor_snapshot', 'harga_satuan', 'billing_resolution']);

        return hash('sha256', json_encode([$state?->is_removed, $state?->packaging_required, $rows->toArray()]));
    }

    public function removeGroup(TransaksiPenjualan $transaction, string $groupId): void
    {
        DB::transaction(function () use ($transaction, $groupId) {
            $trx = $this->lockEditable($transaction);
            $group = $this->clinicalGroup($trx, $groupId);
            $state = $this->selectGroups($trx, collect([$group]))->get($groupId);
            $trx->detailTransaksis()->where('racikan_component_type', 'ingredient')
                ->whereHas('racikanIngredient', fn ($q) => $q->where('id_racikan', $groupId))->delete();
            $trx->detailTransaksis()->where('racikan_component_type', 'packaging')->where('e_resep_racikan_id', $groupId)->delete();
            if (! $state->is_removed) {
                $state->update(['is_removed' => true]);
            }
            $this->synchronizeLocked($trx);
        });
    }

    public function assertFinalizable(TransaksiPenjualan $trx): void
    {
        if (! $this->isComplete($trx)) {
            throw new RuntimeException('Resolusi racikan tidak lengkap atau tidak konsisten: periksa bahan, kemasan, dan satu Jasa Racik.');
        }
    }

    private function isComplete(TransaksiPenjualan $trx): bool
    {
        $details = $this->details($trx);
        $purchased = $this->purchasedGroups($trx, $details);
        $states = $trx->racikanPosGroups()->with('racikan.ingredients')->get();
        $fees = $details->where('racikan_component_type', 'fee');
        $packages = $details->where('racikan_component_type', 'packaging');
        if ($fees->count() !== ($purchased === [] ? 0 : 1)) {
            return false;
        }
        foreach ($states as $state) {
            if (! $state->racikan || $state->racikan->id_eresep !== $trx->id_eresep || $state->racikan->eresep?->status_eresep !== 'final') {
                return false;
            }
            $groupDetails = $details->filter(fn ($d) => $d->racikanIngredient?->id_racikan === $state->e_resep_racikan_id);
            $groupPackaging = $packages->where('e_resep_racikan_id', $state->e_resep_racikan_id);
            if ($state->is_removed) {
                if ($groupDetails->isNotEmpty() || $groupPackaging->isNotEmpty()) {
                    return false;
                }

                continue;
            }
            $required = $state->racikan->ingredients->modelKeys();
            if ($required === [] || ! $state->ingredients_resolved_at
                || array_diff($required, $groupDetails->pluck('e_resep_racikan_ingredient_id')->all()) !== []
                || $state->packaging_required === null || ! $state->packaging_resolved_at
                || ($state->packaging_required ? $groupPackaging->count() !== 1 : $groupPackaging->isNotEmpty())) {
                return false;
            }
        }
        foreach ($purchased as $groupId) {
            if (! $states->contains(fn ($state) => $state->e_resep_racikan_id === $groupId && ! $state->is_removed)) {
                return false;
            }
        }
        foreach ($details as $detail) {
            $type = $detail->racikan_component_type;
            if ($type === null) {
                if ($detail->e_resep_racikan_ingredient_id !== null || $detail->e_resep_racikan_id !== null || $detail->id_item === self::FEE_ITEM_ID) {
                    return false;
                }

                continue;
            }
            if (! in_array($type, ['ingredient', 'packaging', 'fee'], true) || $detail->source !== 'eresep'
                || $detail->eresep_item_id !== null || $detail->rme_layanan_id !== null || ! $detail->item
                || $detail->qty < 1 || $detail->harga_satuan < 0 || $detail->subtotal !== $detail->qty * $detail->harga_satuan
                || ! in_array($detail->billing_resolution, ['automatic', 'manual'], true)
                || ! Coa::whereKey($detail->kode_akun_pendapatan)->exists()) {
                return false;
            }
            if ($type === 'fee') {
                if ($detail->id_item !== self::FEE_ITEM_ID || $detail->qty !== 1 || $detail->racikan_fee_slot !== 1
                    || $detail->item_type_snapshot !== 'jasa' || $detail->billing_resolution !== 'automatic'
                    || $detail->e_resep_racikan_id !== null || $detail->e_resep_racikan_ingredient_id !== null) {
                    return false;
                }
            } elseif ($type === 'packaging') {
                if ($detail->e_resep_racikan_ingredient_id !== null || ! in_array($detail->e_resep_racikan_id, $purchased, true)
                    || $detail->item_type_snapshot !== 'lainnya' || ! $detail->stock_factor_snapshot || $detail->stock_factor_snapshot < 1) {
                    return false;
                }
            } elseif (! $detail->racikanIngredient || $detail->racikanIngredient->id_item !== $detail->id_item
                || $detail->e_resep_racikan_id !== null || $detail->item_type_snapshot !== 'obat'
                || ! $detail->stock_factor_snapshot || $detail->stock_factor_snapshot < 1) {
                return false;
            }
        }

        return true;
    }

    private function purchasedGroups(TransaksiPenjualan $trx, Collection $details): array
    {
        $groups = [];
        foreach ($details->where('racikan_component_type', 'ingredient') as $detail) {
            $ingredient = $detail->racikanIngredient;
            if (! $ingredient || $ingredient->id_item !== $detail->id_item || $ingredient->racikan->id_eresep !== $trx->id_eresep
                || $ingredient->racikan->eresep?->status_eresep !== 'final' || $detail->source !== 'eresep'
                || $detail->e_resep_racikan_id !== null || $detail->eresep_item_id !== null
                || $detail->item_type_snapshot !== 'obat' || $detail->qty < 1 || $detail->stock_factor_snapshot < 1) {
                throw new RuntimeException('Provenance bahan racikan tidak sesuai dengan resep transaksi.');
            }
            $groups[] = $ingredient->id_racikan;
        }

        return array_values(array_unique($groups));
    }

    private function writePackaging(TransaksiPenjualan $trx, RacikanPosGroup $state, Item $item, mixed $unitId, mixed $qty, string $resolution): void
    {
        if (! $item->is_active || $item->tipe_item !== 'lainnya' || $this->cart->isServiceItem($item)) {
            throw new RuntimeException('Kemasan harus berupa Item lainnya aktif.');
        }
        $this->assertRevenue($item);
        if ((! is_int($qty) && ! (is_string($qty) && preg_match('/^[1-9][0-9]*$/D', $qty)))
            || BigDecimal::of((string) $qty)->isLessThan(1) || BigDecimal::of((string) $qty)->isGreaterThan(2147483647)) {
            throw ValidationException::withMessages(['racikan' => 'Jumlah kemasan harus bilangan bulat positif.']);
        }
        $qty = (int) $qty;
        $item->setRelation('itemUnits', $item->itemUnits()->with('satuan')->orderBy('id')->lockForUpdate()->get());
        $units = $item->itemUnits;
        $unit = $units->firstWhere('id', $unitId);
        if ((! is_int($unitId) && ! (is_string($unitId) && preg_match('/^[1-9][0-9]*$/D', $unitId)))
            || ! $unit || ! $unit->satuan || trim($unit->satuan->kode) === '' || $unit->factor_to_base < 1 || $units->where('is_default', true)->count() !== 1
            || $units->where('factor_to_base', 1)->count() !== 1
            || $units->contains(fn ($u) => $u->factor_to_base < 1 || trim((string) $u->satuan?->kode) === '')
            || $units->map(fn ($u) => strtolower(trim((string) $u->satuan?->kode)))->unique()->count() !== $units->count()) {
            throw ValidationException::withMessages(['racikan' => 'Pilih ItemUnit kemasan yang valid dan dimiliki Item terpilih.']);
        }
        if ($resolution === 'automatic' && (! $unit->is_default || $unit->factor_to_base !== 1)) {
            throw new RuntimeException('Satuan kemasan otomatis harus tetap satu unit kemasan per satuan penjualan.');
        }
        $existing = $trx->detailTransaksis()->where('racikan_component_type', 'packaging')
            ->where('e_resep_racikan_id', $state->e_resep_racikan_id)->first();
        if ($existing && $existing->id_item === $item->id_item && $existing->qty === $qty
            && $existing->satuan_snapshot === strtolower(trim($unit->satuan->kode)) && $existing->billing_resolution === $resolution) {
            if ($state->packaging_required !== true || ! $state->packaging_resolved_at) {
                $state->update(['packaging_required' => true, 'packaging_resolved_at' => now()]);
            }

            return;
        }
        $info = $this->cart->resolveUnitInfo($item, $unit->satuan->kode);
        if ($item->harga_default <= 0 || $info['unit_price'] <= 0
            || BigDecimal::of($qty)->multipliedBy($info['factor_to_base'])->isGreaterThan(2147483647)
            || BigDecimal::of($qty)->multipliedBy($info['unit_price'])->isGreaterThan(2147483647)) {
            throw new RuntimeException('Konfigurasikan harga dan faktor kemasan yang valid pada master Item.');
        }
        $otherStock = $trx->detailTransaksis()->where('id_item', $item->id_item)
            ->when($existing, fn ($q) => $q->where('id_detail', '!=', $existing->id_detail))->get()
            ->sum(fn ($d) => $this->cart->stockBaseQty($d, $item));
        if ($otherStock + $qty * $info['factor_to_base'] > $item->stok) {
            throw new RuntimeException('Stok kemasan tidak cukup.');
        }
        if ($existing && $existing->id_item !== $item->id_item) {
            $existing->delete();
            $existing = null;
        }
        $attributes = [
            'id_transaksi' => $trx->id_transaksi, 'id_item' => $item->id_item,
            'e_resep_racikan_id' => $state->e_resep_racikan_id, 'racikan_component_type' => 'packaging', 'source' => 'eresep',
            'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => $info['unit'], 'qty' => $qty,
            'harga_satuan' => $info['unit_price'], 'subtotal' => $qty * $info['unit_price'],
            'kode_akun_pendapatan' => $item->kode_akun_pendapatan, 'stock_factor_snapshot' => $info['factor_to_base'],
            'item_type_snapshot' => 'lainnya', 'billing_resolution' => $resolution,
        ];
        $existing ? $existing->update($attributes) : DetailTransaksi::create($attributes);
        $state->update(['packaging_required' => true, 'packaging_resolved_at' => now()]);
    }

    private function automaticPackaging(EResepRacikan $group): ?array
    {
        $mappings = json_decode((string) Setting::get('racikan_packaging_mappings', '{}'), true);
        $mapping = is_array($mappings) ? ($mappings[strtolower(trim($group->satuan_hasil_snapshot))] ?? null) : null;
        if (! is_array($mapping) || ($mapping['units_per_output'] ?? null) !== 1) {
            return null;
        }
        $total = BigDecimal::of($group->qty_hasil)->stripTrailingZeros();
        if ($total->getScale() > 0 || $total->isLessThan(1) || $total->isGreaterThan(2147483647)) {
            return null;
        }
        $item = Item::with('itemUnits.satuan')->whereKey($mapping['id_item'] ?? '')->lockForUpdate()->first();
        $unit = $item?->sellingUnit();
        if (! $item || $item->tipe_item !== 'lainnya' || ! $item->is_active || ! $unit || $unit->factor_to_base !== 1
            || $item->itemUnits->where('is_default', true)->count() !== 1
            || strtolower(trim((string) $unit->satuan?->kode)) !== strtolower(trim((string) ($mapping['unit_code'] ?? '')))) {
            return null;
        }

        return ['item' => $item, 'unit_id' => $unit->id, 'qty' => $total->toInt()];
    }

    private function clinicalGroup(TransaksiPenjualan $trx, string $groupId): EResepRacikan
    {
        $group = EResepRacikan::with('eresep')->whereKey($groupId)->lockForUpdate()->firstOrFail();
        if ($group->id_eresep !== $trx->id_eresep || $group->eresep?->status_eresep !== 'final') {
            throw new RuntimeException('Racikan tidak sesuai dengan resep final transaksi.');
        }

        return $group;
    }

    private function lockEditable(TransaksiPenjualan $transaction, array $additionalItems = []): TransaksiPenjualan
    {
        $trx = TransaksiPenjualan::whereKey($transaction->id_transaksi)->lockForUpdate()->firstOrFail();
        $this->cart->assertEditable($trx);
        app(TransactionIdentityService::class)->assertConsistent($trx);
        $this->lockRelevantItems($trx, $trx->id_eresep, $additionalItems);

        return $trx;
    }

    /** Shared master rows precede clinical/group locks and are acquired in one sorted batch. */
    public function lockRelevantItems(TransaksiPenjualan $trx, ?string $prescriptionId, array $additionalItems = []): void
    {
        $ids = $trx->detailTransaksis()->pluck('id_item')->all();
        $ids[] = self::FEE_ITEM_ID;
        $groups = EResepRacikan::where('id_eresep', $prescriptionId)->get(['id_racikan', 'satuan_hasil_snapshot']);
        $ids = array_merge($ids, EResepRacikanIngredient::whereIn('id_racikan', $groups->modelKeys())->pluck('id_item')->all(), $additionalItems);
        $mappings = json_decode((string) Setting::get('racikan_packaging_mappings', '{}'), true);
        foreach ($groups as $group) {
            $mapping = is_array($mappings) ? ($mappings[strtolower(trim((string) $group->satuan_hasil_snapshot))] ?? null) : null;
            if (is_array($mapping)) {
                $ids[] = $mapping['id_item'] ?? null;
            }
        }
        Item::whereIn('id_item', array_values(array_unique(array_filter($ids))))->orderBy('id_item')->lockForUpdate()->get();
    }

    private function details(TransaksiPenjualan $trx): Collection
    {
        return $trx->detailTransaksis()->with(['item', 'racikanIngredient.racikan.eresep'])->get();
    }

    private function assertRevenue(Item $item): void
    {
        $account = $item->akunPendapatan;
        if (! $account || ! in_array($account->tipe, ['pendapatan', 'revenue'], true) || $account->status !== 'aktif') {
            throw new RuntimeException('Item racikan memerlukan akun pendapatan aktif yang valid.');
        }
    }
}
