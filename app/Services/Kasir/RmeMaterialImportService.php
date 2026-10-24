<?php

namespace App\Services\Kasir;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Rme;
use App\Models\RmeLayananMaterial;
use App\Models\TransaksiPenjualan;
use App\Services\TransactionIdentityService;
use App\Services\TransactionTotalService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RmeMaterialImportService
{
    public function __construct(private PosCartService $cart) {}

    /** Choices are keyed by material source, never by Item identity. */
    public function import(TransaksiPenjualan $transaction, string $rmeId, array $manual = []): array
    {
        return DB::transaction(function () use ($transaction, $rmeId, $manual) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($transaction->id_transaksi, $rmeId);
            $this->cart->assertEditable($trx);
            $rme = Rme::whereKey($rmeId)->lockForUpdate()->firstOrFail();
            if ($rme->status_rme !== Rme::STATUS_FINAL) {
                throw new RuntimeException('Material hanya dapat diimpor dari RME final.');
            }
            app(TransactionIdentityService::class)->inherit($trx, $rme);
            $trx->save();
            $billedServiceIds = $trx->detailTransaksis()->whereNotNull('rme_layanan_id')->pluck('rme_layanan_id');
            $sources = RmeLayananMaterial::with('rmeLayanan')->whereHas('rmeLayanan', fn ($q) => $q->where('id_rme', $rmeId))
                ->whereIn('rme_layanan_id', $billedServiceIds)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($manual as $id => $choice) {
                if (! ctype_digit((string) $id) || ! $sources->contains('id', (int) $id) || ! is_array($choice)
                    || array_diff(array_keys($choice), ['qty', 'item_unit_id']) !== []) {
                    throw ValidationException::withMessages(['materials' => 'Pilih material dari RME ini tanpa mengganti barang.']);
                }
            }
            $items = Item::whereIn('id_item', $sources->pluck('id_item')->filter()->unique())->orderBy('id_item')->lockForUpdate()->get()->keyBy('id_item');
            $units = ItemUnit::with('satuan')->whereIn('id_item', $items->keys())->orderBy('id')->lockForUpdate()->get()->groupBy('id_item');
            foreach ($items as $item) {
                $item->setRelation('itemUnits', $units->get($item->id_item, collect()));
            }
            $added = 0;
            $unresolved = [];
            foreach ($sources as $source) {
                if (! $trx->detailTransaksis()->where('rme_layanan_id', $source->rme_layanan_id)->exists()) {
                    throw new RuntimeException('Layanan asal material belum tersedia pada transaksi. Muat ulang transaksi dan impor kunjungan kembali.');
                }
                if ($trx->detailTransaksis()->where('rme_layanan_material_id', $source->id)->exists()) {
                    continue; // Persisted manual choices and all billing snapshots survive retries.
                }
                $item = $items->get($source->id_item);
                if (! $item || ! $item->is_active || $item->tipe_item !== 'lainnya' || $this->cart->isServiceItem($item)) {
                    throw new RuntimeException('Material harus menunjuk barang aktif bertipe lainnya. Periksa master barang.');
                }
                $choice = $manual[$source->id] ?? null;
                $resolution = $choice !== null ? $this->manual($item, $choice) : $this->automatic($source, $item);
                if ($resolution === null) {
                    $unresolved[] = $source->id;

                    continue;
                }
                $qty = $resolution['qty'];
                $info = $resolution['unit'];
                if ($qty < 1 || BigDecimal::of($qty)->multipliedBy($info['factor_to_base'])->isGreaterThan(2147483647)
                    || $info['unit_price'] < 0 || BigDecimal::of($qty)->multipliedBy($info['unit_price'])->isGreaterThan(2147483647)) {
                    throw new RuntimeException('Jumlah, faktor stok, atau nilai tagihan material tidak valid.');
                }
                $this->assertAccount($item->kode_akun_pendapatan);
                $existingStock = $trx->detailTransaksis()->where('id_item', $item->id_item)->get()
                    ->sum(fn ($detail) => $this->cart->stockBaseQty($detail, $item));
                if ($existingStock + $qty * $info['factor_to_base'] > $item->stok) {
                    throw new RuntimeException('Stok tidak cukup untuk '.$item->nama_item.'.');
                }
                DetailTransaksi::create([
                    'id_transaksi' => $trx->id_transaksi, 'id_item' => $item->id_item,
                    'rme_layanan_material_id' => $source->id, 'source' => 'manual',
                    'nama_item_snapshot' => $source->nama_item_snapshot, 'satuan_snapshot' => $info['unit'],
                    'qty' => $qty, 'harga_satuan' => $info['unit_price'], 'subtotal' => $qty * $info['unit_price'],
                    'kode_akun_pendapatan' => $item->kode_akun_pendapatan, 'stock_factor_snapshot' => $info['factor_to_base'],
                    'item_type_snapshot' => 'lainnya', 'billing_resolution' => $choice !== null ? 'manual' : 'automatic',
                ]);
                $added++;
            }
            $totals = app(TransactionTotalService::class)->calculate($trx->fresh());
            $trx->update(['subtotal' => $totals['subtotal'], 'total' => $totals['total']]);

            return ['added' => $added, 'unresolved' => $unresolved, 'resolved' => $unresolved === []];
        });
    }

    /** Reconcile an existing editable cart using its authoritative final RME. */
    public function reconcile(TransaksiPenjualan $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($transaction->id_transaksi);
            if ($this->cart->isLocked($trx) || ! $trx->id_rme) {
                return;
            }
            $rme = Rme::whereKey($trx->id_rme)->lockForUpdate()->first();
            if ($rme?->status_rme === Rme::STATUS_FINAL && $rme->layanan()->whereHas('materials')->exists()) {
                $this->import($trx, $rme->id_rme);
            }
        });
    }

    /** Read-only presentation of clinical and purchased material rows. */
    public function describe(TransaksiPenjualan $trx): Collection
    {
        if (! $trx->id_rme || $trx->rme?->status_rme !== Rme::STATUS_FINAL) {
            return collect();
        }
        $details = $trx->detailTransaksis()->whereNotNull('rme_layanan_material_id')->get()->keyBy('rme_layanan_material_id');

        $billedServiceIds = $trx->detailTransaksis()->whereNotNull('rme_layanan_id')->pluck('rme_layanan_id');

        return RmeLayananMaterial::with(['rmeLayanan', 'item.itemUnits.satuan'])
            ->whereHas('rmeLayanan', fn ($q) => $q->where('id_rme', $trx->id_rme))
            ->whereIn('rme_layanan_id', $billedServiceIds)->orderBy('id')->get()
            ->map(fn ($source) => [
                'id' => $source->id, 'service_id' => $source->rme_layanan_id, 'service_name' => $source->rmeLayanan->nama_layanan,
                'name' => $source->nama_item_snapshot, 'clinical_qty' => (string) BigDecimal::of($source->qty)->stripTrailingZeros(),
                'clinical_unit' => $source->satuan_snapshot, 'detail' => $details->get($source->id),
                'units' => $source->item?->itemUnits->filter(fn ($unit) => $unit->factor_to_base > 0 && $unit->satuan) ?? collect(),
            ]);
    }

    public function assertFinalizable(TransaksiPenjualan $trx): void
    {
        $details = $trx->detailTransaksis()->with(['rmeLayananMaterial.rmeLayanan.rme', 'item'])->whereNotNull('rme_layanan_material_id')->get();
        $billedServiceIds = $trx->detailTransaksis()->whereNotNull('rme_layanan_id')->pluck('rme_layanan_id');
        $required = $trx->id_rme ? RmeLayananMaterial::whereHas('rmeLayanan', fn ($q) => $q->where('id_rme', $trx->id_rme))
            ->whereIn('rme_layanan_id', $billedServiceIds)->pluck('id') : collect();
        if ($required->diff($details->pluck('rme_layanan_material_id'))->isNotEmpty()) {
            throw new RuntimeException('Resolusi tagihan material RME belum lengkap. Sinkronkan dan tetapkan jumlah tagihan terlebih dahulu.');
        }
        foreach ($details as $detail) {
            $source = $detail->rmeLayananMaterial;
            $rme = $source?->rmeLayanan?->rme;
            if (! $source || ! $rme || $rme->status_rme !== Rme::STATUS_FINAL || $rme->id_rme !== $trx->id_rme
                || $rme->id_pasien !== $trx->id_pasien || $rme->id_dokter !== $trx->id_dokter
                || ! $detail->item || $detail->id_item !== $source->id_item
                || $detail->rme_layanan_id !== null || $detail->eresep_item_id !== null
                || $detail->e_resep_racikan_ingredient_id !== null || $detail->e_resep_racikan_id !== null || $detail->racikan_component_type !== null
                || $detail->source !== 'manual' || $detail->item_type_snapshot !== 'lainnya'
                || ! in_array($detail->billing_resolution, ['automatic', 'manual'], true)
                || $detail->qty < 1 || $detail->stock_factor_snapshot < 1 || trim((string) $detail->satuan_snapshot) === ''
                || BigDecimal::of($detail->qty)->multipliedBy($detail->stock_factor_snapshot)->isGreaterThan(2147483647)
                || $detail->harga_satuan < 0 || $detail->subtotal !== $detail->qty * $detail->harga_satuan
                || ! $trx->detailTransaksis()->where('rme_layanan_id', $source->rme_layanan_id)->where('id_item', $source->rmeLayanan->id_item)->exists()) {
                throw new RuntimeException('Provenance atau resolusi tagihan material RME tidak valid.');
            }
            $this->assertAccount($detail->kode_akun_pendapatan);
            $this->cart->stockBaseQty($detail, $detail->item);
        }
    }

    public function automatic(RmeLayananMaterial $source, Item $item): ?array
    {
        $qty = BigDecimal::of($source->qty);
        if ($qty->isLessThanOrEqualTo(0) || ! $this->validUnits($item)) {
            return null;
        }
        try {
            $qty->toScale(0, RoundingMode::UNNECESSARY); // Fractional clinical usage always requires a cashier choice.
            $matches = $item->itemUnits->filter(fn ($unit) => strtolower(trim($unit->satuan->kode)) === strtolower(trim($source->satuan_snapshot)));
            if ($matches->count() !== 1) {
                return null;
            }
            $selling = $item->sellingUnit();
            try {
                $sold = $qty->multipliedBy($matches->first()->factor_to_base)->dividedBy($selling->factor_to_base, 0, RoundingMode::UNNECESSARY);
            } catch (\Brick\Math\Exception\RoundingNecessaryException) {
                // A known whole physical unit is deterministic even when a box is the default.
                $selling = $matches->first();
                $sold = $qty;
            }
            if ($sold->isLessThan(1) || $sold->isGreaterThan(2147483647)) {
                return null;
            }

            return ['qty' => $sold->toInt(), 'unit' => $this->cart->resolveUnitInfo($item, $selling->satuan->kode)];
        } catch (\Brick\Math\Exception\RoundingNecessaryException) {
            return null;
        }
    }

    private function manual(Item $item, array $choice): array
    {
        $qty = $choice['qty'] ?? null;
        $unitId = $choice['item_unit_id'] ?? null;
        if ((! is_int($qty) && ! (is_string($qty) && preg_match('/^[1-9][0-9]*$/D', $qty)))
            || BigDecimal::of((string) $qty)->isLessThan(1) || BigDecimal::of((string) $qty)->isGreaterThan(2147483647)
            || (! is_int($unitId) && ! (is_string($unitId) && preg_match('/^[1-9][0-9]*$/D', $unitId)))
            || ! $this->validUnits($item) || ! ($unit = $item->itemUnits->firstWhere('id', $unitId))) {
            throw ValidationException::withMessages(['materials' => 'Pilih satuan barang yang valid dan jumlah tagihan bulat positif.']);
        }

        return ['qty' => (int) $qty, 'unit' => $this->cart->resolveUnitInfo($item, $unit->satuan->kode)];
    }

    private function validUnits(Item $item): bool
    {
        $units = $item->itemUnits;

        return $units->isNotEmpty() && $units->where('is_default', true)->count() === 1
            && $units->where('factor_to_base', 1)->count() === 1
            && $units->every(fn ($unit) => $unit->factor_to_base > 0 && trim((string) $unit->satuan?->kode) !== '')
            && $units->map(fn ($unit) => strtolower(trim($unit->satuan->kode)))->unique()->count() === $units->count();
    }

    private function assertAccount(?string $code): void
    {
        $account = $code ? Coa::find($code) : null;
        if (! $account || ! in_array($account->tipe, ['pendapatan', 'revenue'], true) || $account->status !== 'aktif') {
            throw new RuntimeException('Akun pendapatan material belum valid. Periksa master barang.');
        }
    }
}
