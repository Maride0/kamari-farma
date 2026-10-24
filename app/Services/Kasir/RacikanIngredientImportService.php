<?php

namespace App\Services\Kasir;

use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\TransaksiPenjualan;
use App\Services\RacikanDoseCalculator;
use App\Services\TransactionIdentityService;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RacikanIngredientImportService
{
    public function __construct(private PosCartService $cart) {}

    /** Manual choices are keyed by clinical ingredient ID, never by Item ID. */
    public function import(TransaksiPenjualan $transaction, string $prescriptionId, array $manual = []): array
    {
        return DB::transaction(function () use ($transaction, $prescriptionId, $manual) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($transaction->id_transaksi, null, $prescriptionId);
            $this->cart->assertEditable($trx);
            app(RacikanPosComponentService::class)->lockRelevantItems($trx, $prescriptionId);
            $prescription = EResep::whereKey($prescriptionId)->lockForUpdate()->firstOrFail();
            if ($prescription->status_eresep !== 'final') {
                throw new RuntimeException('e-Resep racikan belum final.');
            }
            app(TransactionIdentityService::class)->inherit($trx, prescription: $prescription);

            // id_eresep is the existing ordinary-import marker. Do not claim it
            // before that flow has imported a mixed prescription's ordinary items.
            if ($trx->id_eresep === null && $prescription->items()->exists()) {
                throw new RuntimeException('Impor item resep biasa terlebih dahulu sebelum racikan.');
            }

            $groups = EResepRacikan::where('id_eresep', $prescriptionId)->orderBy('id_racikan')->lockForUpdate()->get();
            $ingredients = EResepRacikanIngredient::whereIn('id_racikan', $groups->modelKeys())
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($ingredients as $ingredient) {
                $ingredient->setRelation('racikan', $groups->find($ingredient->id_racikan));
            }
            $this->validateManualSources($manual, $ingredients);
            if ($ingredients->isEmpty()) {
                throw new RuntimeException('Resep tidak memiliki bahan racikan.');
            }
            $trx->id_eresep = $prescriptionId;
            $trx->save();
            $components = app(RacikanPosComponentService::class);
            $states = $components->selectGroups($trx, $groups);

            $items = Item::whereIn('id_item', $ingredients->pluck('id_item')->unique())
                ->orderBy('id_item')->lockForUpdate()->get()->keyBy('id_item');
            $units = ItemUnit::with('satuan')->whereIn('id_item', $items->keys())
                ->orderBy('id')->lockForUpdate()->get()->groupBy('id_item');
            foreach ($items as $item) {
                $item->setRelation('itemUnits', $units->get($item->id_item, collect()));
            }

            $added = 0;
            $unresolved = [];
            foreach ($ingredients as $ingredient) {
                $state = $states->get($ingredient->id_racikan);
                if ($state->is_removed) {
                    if (isset($manual[$ingredient->id])) {
                        throw ValidationException::withMessages(['racikan' => 'Racikan sudah dihapus dari pembelian.']);
                    }

                    continue;
                }
                if ($trx->detailTransaksis()->where('e_resep_racikan_ingredient_id', $ingredient->id)->exists()) {
                    continue;
                }
                $item = $items->get($ingredient->id_item);
                if (! $item || ! $item->is_active || $item->tipe_item !== 'obat' || $this->cart->isServiceItem($item)) {
                    throw new RuntimeException('Bahan racikan harus menunjuk Item obat aktif: '.$ingredient->id_item);
                }
                $total = $this->totalUsage($ingredient);
                $choice = $manual[$ingredient->id] ?? null;
                $automatic = $this->automaticResolution($item, $ingredient, $total);
                if ($state->ingredients_resolved_at !== null && $automatic === null && $choice === null) {
                    $state->update(['ingredients_resolved_at' => null]);
                    $unresolved[] = $ingredient->id;

                    continue;
                }
                if ($choice !== null && $automatic !== null) {
                    throw ValidationException::withMessages(['racikan' => 'Bahan ini memiliki konversi terverifikasi; gunakan tagihan otomatis.']);
                }
                $resolution = $choice !== null
                    ? $this->manualResolution($item, $choice)
                    : $automatic;
                if ($resolution === null) {
                    $unresolved[] = $ingredient->id;

                    continue;
                }
                $qty = $resolution['qty'];
                $info = $resolution['unit'];
                $this->assertQuantityBounds($qty, $info['factor_to_base'], $info['unit_price']);
                $currentStock = $trx->detailTransaksis()->where('id_item', $item->id_item)->get()
                    ->sum(fn ($detail) => $this->cart->stockBaseQty($detail, $item));
                if ($currentStock + $qty * $info['factor_to_base'] > $item->stok) {
                    throw new RuntimeException('Stok tidak cukup untuk '.$item->nama_item.'.');
                }
                // Transaction-first serialization plus the R1 database unique key
                // protect identity even when multiple imports race.
                DetailTransaksi::create([
                    'id_transaksi' => $trx->id_transaksi,
                    'id_item' => $item->id_item,
                    'e_resep_racikan_ingredient_id' => $ingredient->id,
                    'racikan_component_type' => 'ingredient',
                    'source' => 'eresep',
                    'nama_item_snapshot' => $ingredient->nama_item_snapshot ?: $item->nama_item,
                    'satuan_snapshot' => $info['unit'],
                    'qty' => $qty,
                    'harga_satuan' => $info['unit_price'],
                    'subtotal' => $qty * $info['unit_price'],
                    'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                    'stock_factor_snapshot' => $info['factor_to_base'],
                    'item_type_snapshot' => 'obat',
                    'billing_resolution' => $choice !== null ? 'manual' : 'automatic',
                ]);
                $added++;
            }

            $trx->id_eresep = $prescriptionId;
            $trx = $components->synchronize($trx);

            return ['added' => $added, 'unresolved' => $unresolved, 'resolved' => $trx->racikan_pos_resolved_at !== null];
        });
    }

    /** Reconcile only the prescription already authoritatively linked to this cart. */
    public function reconcile(TransaksiPenjualan $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($transaction->id_transaksi);
            if ($this->cart->isLocked($trx) || ! $trx->id_eresep) {
                return;
            }
            $prescription = EResep::whereKey($trx->id_eresep)->first();
            if ($prescription?->status_eresep === 'final' && $prescription->racikans()->whereHas('ingredients')->exists()) {
                $this->import($trx, $prescription->id_eresep);
            }
        });
    }

    /** Read-only information for the transaction list. */
    public function describe(TransaksiPenjualan $trx): Collection
    {
        if (! $trx->id_eresep || $trx->eResep?->status_eresep !== 'final') {
            return collect();
        }
        $details = $trx->detailTransaksis()->with('item.itemUnits.satuan')->whereNotNull('e_resep_racikan_ingredient_id')->get()
            ->keyBy('e_resep_racikan_ingredient_id');
        $states = $trx->racikanPosGroups()->get()->keyBy('e_resep_racikan_id');

        return EResepRacikanIngredient::with(['racikan', 'item.itemUnits.satuan'])
            ->whereHas('racikan', fn ($query) => $query->where('id_eresep', $trx->id_eresep))
            ->orderBy('id')->get()->map(function ($ingredient) use ($details, $states) {
                $detail = $details->get($ingredient->id);
                $item = $ingredient->item;
                $total = $this->totalUsage($ingredient);

                return [
                    'ingredient_id' => $ingredient->id,
                    'group_id' => $ingredient->id_racikan,
                    'racikan_name' => $ingredient->racikan->nama_racikan,
                    'ingredient_name' => $ingredient->nama_item_snapshot ?: $item?->nama_item,
                    'total_usage' => $total instanceof BigRational ? (string) $total->toScale(RacikanDoseCalculator::BATCH_DISPLAY_SCALE, RoundingMode::HALF_UP)->stripTrailingZeros() : (string) $total->stripTrailingZeros(),
                    'clinical_unit' => $ingredient->satuan_snapshot,
                    'clinical' => \App\View\RacikanPresentation::structured($ingredient),
                    'detail' => $detail,
                    'removed' => (bool) $states->get($ingredient->id_racikan)?->is_removed,
                    'automatic' => ! $detail && $item && $item->is_active && $item->tipe_item === 'obat'
                        ? $this->automaticResolution($item, $ingredient, $total)
                        : null,
                    'units' => $item?->itemUnits->filter(fn ($unit) => $unit->factor_to_base === 1 && $unit->satuan)
                        ->map(fn ($unit) => ['id' => $unit->id, 'code' => $unit->satuan->kode]) ?? collect(),
                ];
            });
    }

    /** Read-only plan shared by whole-visit stock preflight and ingredient import. */
    public function plannedResolution(Item $item, EResepRacikanIngredient $ingredient): ?array
    {
        return $this->automaticResolution($item, $ingredient, $this->totalUsage($ingredient));
    }

    private function totalUsage(EResepRacikanIngredient $ingredient): BigDecimal|BigRational
    {
        app(RacikanDoseCalculator::class)->validateSnapshot($ingredient);
        if ($ingredient->isStructuredDose()) {
            return app(RacikanDoseCalculator::class)->batch($ingredient->dose_value, $ingredient->strength_value_snapshot, $ingredient->racikan->qty_hasil);
        }
        $qty = BigDecimal::of($ingredient->qty);
        $output = BigDecimal::of($ingredient->racikan->qty_hasil);
        if ($qty->isLessThanOrEqualTo(0) || $output->isLessThanOrEqualTo(0)) {
            throw new RuntimeException('Jumlah klinis bahan dan hasil racikan harus positif.');
        }

        return $qty->multipliedBy($output);
    }

    private function automaticResolution(Item $item, EResepRacikanIngredient $ingredient, BigDecimal|BigRational $total): ?array
    {
        if ($ingredient->isStructuredDose()) {
            if (! $this->validUnits($item)
                || strtoupper(trim($item->itemUnits->sole(fn ($unit) => $unit->factor_to_base === 1)->satuan->kode)) !== $ingredient->strength_denominator_snapshot) {
                throw new RuntimeException('Satuan dasar master tidak sesuai snapshot bahan racikan.');
            }
            $info = $this->cart->resolveUnitInfo($item, $ingredient->strength_denominator_snapshot);
            $info['unit'] = $ingredient->strength_denominator_snapshot;

            return [
                'qty' => app(RacikanDoseCalculator::class)->billed($ingredient->dose_value, $ingredient->strength_value_snapshot, $ingredient->racikan->qty_hasil),
                'unit' => $info,
            ];
        }
        $clinical = strtolower(trim((string) $ingredient->satuan_snapshot));
        if ($clinical === '') {
            return null;
        }
        if ($item->itemUnits->isEmpty()) {
            $sell = strtolower(trim((string) $item->satuan));
            if ($sell === '' || $clinical !== $sell) {
                return null;
            }
            $info = $this->cart->defaultUnitInfo($item);
            $quantity = $total->toScale(0, RoundingMode::CEILING);
        } else {
            if (! $this->validUnits($item)) {
                return null;
            }
            $clinicalUnits = $item->itemUnits->filter(fn ($unit) => strtolower(trim($unit->satuan->kode)) === $clinical);
            if ($clinicalUnits->count() !== 1) {
                return null;
            }
            // Bill whole base units, never whole default-selling packages.
            $base = $item->itemUnits->sole(fn ($unit) => $unit->factor_to_base === 1);
            $info = $this->cart->resolveUnitInfo($item, $base->satuan->kode);
            $quantity = $total->multipliedBy($clinicalUnits->first()->factor_to_base)
                ->toScale(0, RoundingMode::CEILING);
        }
        if ($quantity->isGreaterThan(2147483647)) {
            throw new RuntimeException('Jumlah penjualan racikan melebihi batas.');
        }

        return ['qty' => $quantity->toInt(), 'unit' => $info];
    }

    private function manualResolution(Item $item, array $choice): array
    {
        $qty = $choice['qty'] ?? null;
        $unitId = $choice['item_unit_id'] ?? null;
        if ((! is_int($qty) && ! (is_string($qty) && preg_match('/^[1-9][0-9]*$/D', $qty)))
            || BigDecimal::of((string) $qty)->isLessThan(1)
            || BigDecimal::of((string) $qty)->isGreaterThan(2147483647)) {
            throw ValidationException::withMessages(['racikan' => 'Jumlah tagihan harus bilangan bulat positif.']);
        }
        if ((! is_int($unitId) && ! (is_string($unitId) && preg_match('/^[1-9][0-9]*$/D', $unitId)))
            || ! $this->validUnits($item)) {
            throw ValidationException::withMessages(['racikan' => 'Pilih satuan dasar valid milik bahan racikan; periksa konfigurasi satuan.']);
        }
        $unit = $item->itemUnits->firstWhere('id', $unitId);
        if (! $unit || $unit->factor_to_base !== 1) {
            throw ValidationException::withMessages(['racikan' => 'Pilih satuan dasar valid milik bahan racikan; periksa konfigurasi satuan.']);
        }

        return ['qty' => (int) $qty, 'unit' => $this->cart->resolveUnitInfo($item, $unit->satuan->kode)];
    }

    private function validUnits(Item $item): bool
    {
        $units = $item->itemUnits;

        return $units->isNotEmpty()
            && $units->where('is_default', true)->count() === 1
            && $units->where('factor_to_base', 1)->count() === 1
            && $units->every(fn ($unit) => $unit->factor_to_base > 0 && trim((string) $unit->satuan?->kode) !== '')
            && $units->map(fn ($unit) => strtolower(trim($unit->satuan->kode)))->unique()->count() === $units->count();
    }

    private function validateManualSources(array $manual, Collection $ingredients): void
    {
        foreach ($manual as $id => $choice) {
            if (! ctype_digit((string) $id) || ! $ingredients->contains('id', (int) $id) || ! is_array($choice)
                || array_diff(array_keys($choice), ['item_unit_id', 'qty']) !== []) {
                throw ValidationException::withMessages(['racikan' => 'Resolusi harus menunjuk bahan dari resep terpilih tanpa mengganti Item.']);
            }
        }
    }

    private function assertQuantityBounds(int $qty, int $factor, int $price): void
    {
        if ($qty < 1 || $factor < 1 || $price < 0
            || BigDecimal::of($qty)->multipliedBy($factor)->isGreaterThan(2147483647)
            || BigDecimal::of($qty)->multipliedBy($price)->isGreaterThan(2147483647)) {
            throw new RuntimeException('Jumlah, faktor stok, atau nilai tagihan racikan tidak valid.');
        }
    }
}
