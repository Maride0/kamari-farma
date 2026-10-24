<?php

namespace App\Services\Kasir;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\RacikanPosGroup;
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
            if (in_array($state->e_resep_racikan_id, $purchased, true)) {
                $packaging = $trx->detailTransaksis()->where('racikan_component_type', 'packaging')
                    ->where('e_resep_racikan_id', $state->e_resep_racikan_id)->get();
                if (! $this->requiresPerkamen($state->racikan)) {
                    $trx->detailTransaksis()->whereIn('id_detail', $packaging->pluck('id_detail'))->delete();
                    if ($state->packaging_required !== false || ! $state->packaging_resolved_at) {
                        $state->update(['packaging_required' => false, 'packaging_resolved_at' => now()]);
                    }
                } else {
                    $qty = $this->packagingQuantity($state->racikan);
                    $item = Item::whereKey(self::PACKAGING_ITEM_ID)->lockForUpdate()->first();
                    if (! $item || ! $item->is_active || $item->tipe_item !== 'lainnya' || $item->harga_default <= 0
                        || $item->kode_akun_pendapatan !== '416') {
                        throw new RuntimeException('Kertas Perkamen (ITM005) belum siap: periksa tipe, status, harga, dan akun 416 pada master Item.');
                    }
                    $this->assertRevenue($item);
                    $existing = $packaging->firstWhere('id_item', self::PACKAGING_ITEM_ID);
                    if ($existing && $existing->qty === $qty && $existing->satuan_snapshot === 'lembar'
                        && $existing->stock_factor_snapshot >= 1 && $existing->item_type_snapshot === 'lainnya'
                        && $existing->kode_akun_pendapatan === '416') {
                        // Keep already resolved price/unit/factor snapshots across retries.
                        $trx->detailTransaksis()->whereIn('id_detail', $packaging->where('id_item', '!=', self::PACKAGING_ITEM_ID)->pluck('id_detail'))->delete();
                        if ($state->packaging_required !== true || ! $state->packaging_resolved_at) {
                            $state->update(['packaging_required' => true, 'packaging_resolved_at' => now()]);
                        }
                    } else {
                        $automatic = $this->automaticPackaging($state->racikan);
                        $this->writePackaging($trx, $state, $automatic['item'], $automatic['unit_id'], $automatic['qty'], 'automatic');
                        $trx->detailTransaksis()->where('racikan_component_type', 'packaging')->where('e_resep_racikan_id', $state->e_resep_racikan_id)
                            ->where('id_item', '!=', self::PACKAGING_ITEM_ID)->delete();
                    }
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

    /** Retired cashier selection API: no request may substitute or omit packaging. */
    public function resolvePackaging(TransaksiPenjualan $transaction, string $groupId, array $choice): void
    {
        DB::transaction(function () use ($transaction) {
            $this->lockEditable($transaction);
            throw ValidationException::withMessages(['racikan' => 'Kemasan racikan ditentukan otomatis dari bentuk hasil racikan.']);
        });
    }

    public function removeGroup(TransaksiPenjualan $transaction, string $groupId): void
    {
        DB::transaction(function () use ($transaction, $groupId) {
            $trx = $this->lockEditable($transaction);
            $group = $this->clinicalGroup($trx, $groupId);
            $state = $trx->racikanPosGroups()->where('e_resep_racikan_id', $group->id_racikan)
                ->lockForUpdate()->firstOrFail();
            $ingredientIds = $group->ingredients()->pluck('id');

            $trx->detailTransaksis()->where(function ($query) use ($group, $ingredientIds) {
                $query->whereIn('e_resep_racikan_ingredient_id', $ingredientIds)
                    ->orWhere('e_resep_racikan_id', $group->id_racikan);
            })->delete();
            $state->update(['is_removed' => true]);
            $this->synchronizeLocked($trx);
        });
    }

    /** Authoritative billing-row totals, with the shared fee represented once. */
    public function groupTotals(TransaksiPenjualan $trx): Collection
    {
        $details = $trx->detailTransaksis()->with('racikanIngredient')->get();
        $states = $trx->racikanPosGroups()->where('is_removed', false)
            ->orderBy('id')->get();
        $totals = $states->mapWithKeys(function ($state) use ($details) {
            $ingredients = $details->filter(fn ($detail) => $detail->racikan_component_type === 'ingredient'
                && $detail->racikanIngredient?->id_racikan === $state->e_resep_racikan_id);
            $packaging = $details->filter(fn ($detail) => $detail->racikan_component_type === 'packaging'
                && $detail->e_resep_racikan_id === $state->e_resep_racikan_id);

            return [$state->e_resep_racikan_id => (int) $ingredients->sum('subtotal') + (int) $packaging->sum('subtotal')];
        });

        if ($states->isNotEmpty()) {
            $first = $states->first()->e_resep_racikan_id;
            $totals[$first] = (int) ($totals[$first] ?? 0)
                + (int) $details->where('racikan_component_type', 'fee')->sum('subtotal');
        }

        return $totals;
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
            $expectedPackaging = $this->requiresPerkamen($state->racikan);
            if ($state->packaging_required !== $expectedPackaging) {
                return false;
            }
            if ($expectedPackaging) {
                $row = $groupPackaging->first();
                try {
                    $qty = $this->packagingQuantity($state->racikan);
                } catch (RuntimeException $exception) {
                    return false;
                }
                if (! $row || $row->id_item !== self::PACKAGING_ITEM_ID || $row->qty !== $qty
                    || $row->satuan_snapshot !== 'lembar' || $row->kode_akun_pendapatan !== '416') {
                    return false;
                }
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

    /** Uses the same packaging rule as synchronization without creating billing rows. */
    public function plannedPackaging(EResepRacikan $group): ?array
    {
        return $this->requiresPerkamen($group) ? $this->automaticPackaging($group) : null;
    }

    private function requiresPerkamen(EResepRacikan $group): bool
    {
        return in_array(strtolower(trim($group->satuan_hasil_snapshot)), ['bungkus', 'puyer'], true);
    }

    private function packagingQuantity(EResepRacikan $group): int
    {
        $qty = BigDecimal::of($group->qty_hasil)->stripTrailingZeros();
        if ($qty->getScale() > 0 || $qty->isLessThan(1) || $qty->isGreaterThan(2147483647)) {
            throw new RuntimeException('Jumlah hasil racikan bungkus/puyer harus bilangan bulat positif untuk Kertas Perkamen.');
        }

        return $qty->toInt();
    }

    private function automaticPackaging(EResepRacikan $group): array
    {
        $qty = $this->packagingQuantity($group);
        $item = Item::with('itemUnits.satuan')->whereKey(self::PACKAGING_ITEM_ID)->lockForUpdate()->first();
        $unit = $item?->sellingUnit();
        if (! $item || ! $unit || ! $unit->is_default || $unit->factor_to_base !== 1
            || strtolower(trim((string) $unit->satuan?->kode)) !== 'lembar') {
            throw new RuntimeException('ITM005 harus memiliki satuan penjualan lembar dengan faktor stok yang valid.');
        }

        return ['item' => $item, 'unit_id' => $unit->id, 'qty' => $qty];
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
        $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($transaction->id_transaksi);
        $this->cart->assertEditable($trx);
        app(TransactionIdentityService::class)->assertConsistent($trx);
        app(\App\Services\ClinicalSaleClaimService::class)->assertOwner($trx);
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
        $ids[] = self::PACKAGING_ITEM_ID;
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
