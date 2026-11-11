<?php

namespace App\Services\Kasir;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\PosBillingExclusion;
use App\Models\TransaksiPenjualan;
use App\Services\TransactionIdentityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class PosCartService
{
    public const CONSULTATION_ITEM_ID = 'JSA001';

    private const MANUAL_SERVICE_BLOCKLIST = ['JSA001', 'JSA010'];

    public const CLINICAL_READ_ONLY = 'Jumlah dan satuan item dari RME/e-Resep tidak dapat diubah di kasir.';

    public const CONSULTATION_REQUIRED = 'Biaya konsultasi wajib tetap ada pada transaksi kunjungan.';

    /** Keep the picker and crafted-request eligibility rule identical. */
    public function manualItemsQuery(): Builder
    {
        return Item::query()->where('is_active', true)
            ->where(function (Builder $query) {
                $query->where(function (Builder $retail) {
                    $retail->whereIn('tipe_item', ['obat', 'lainnya'])
                        ->where('id_item', 'not like', 'JSA%');
                })
                    ->orWhere(function (Builder $services) {
                        $services->where('tipe_item', 'jasa')
                            ->where('manual_pos_allowed', true)
                            ->whereNotIn('id_item', self::MANUAL_SERVICE_BLOCKLIST);
                    });
            });
    }

    public function assertManualItemEligible(Item $item): void
    {
        if (! $this->manualItemsQuery()->whereKey($item->id_item)->exists()) {
            throw new RuntimeException('Item tidak tersedia untuk penjualan manual. Layanan klinis harus berasal dari RME/e-Resep.');
        }
    }

    public function isClinicalDetail(DetailTransaksi $detail, ?TransaksiPenjualan $trx = null): bool
    {
        if ($detail->source === 'eresep' || $detail->eresep_item_id !== null
            || $detail->rme_layanan_id !== null || $detail->rme_layanan_material_id !== null
            || $detail->racikan_component_type !== null || $detail->e_resep_racikan_id !== null
            || $detail->e_resep_racikan_ingredient_id !== null
            || $detail->id_item === RacikanPosComponentService::FEE_ITEM_ID) {
            return true;
        }

        // The generated consultation predates service-row foreign keys and is
        // stored as source=manual. Its clinical transaction is the provenance.
        $service = $detail->item_type_snapshot === 'jasa'
            || str_starts_with((string) $detail->id_item, 'JSA')
            || ($detail->item && $this->isServiceItem($detail->item));
        if (! $service) {
            return false;
        }
        $trx ??= $detail->transaksiPenjualan;

        return $trx && ($trx->id_rme !== null || $trx->eResep?->id_rme !== null);
    }

    /** Consultation is the only clinical billing copy that a cashier cannot exclude. */
    public function isConsultationDetail(DetailTransaksi $detail, ?TransaksiPenjualan $trx = null): bool
    {
        if ($detail->id_item === self::CONSULTATION_ITEM_ID) {
            return true;
        }

        if ($detail->rme_layanan_id !== null || $detail->rme_layanan_material_id !== null
            || $detail->eresep_item_id !== null || $detail->racikan_component_type !== null
            || $detail->e_resep_racikan_id !== null || $detail->e_resep_racikan_ingredient_id !== null) {
            return false;
        }

        $trx ??= $detail->transaksiPenjualan;

        return $trx !== null && ($trx->id_rme !== null || $trx->eResep?->id_rme !== null)
            && ($detail->item_type_snapshot === 'jasa'
                || str_starts_with((string) $detail->id_item, 'JSA')
                || ($detail->item && $this->isServiceItem($detail->item)));
    }

    /** Racikan components are removed through their group action, never line by line. */
    public function canRemoveBillingDetail(DetailTransaksi $detail, ?TransaksiPenjualan $trx = null): bool
    {
        return ! $this->isConsultationDetail($detail, $trx)
            && $detail->racikan_component_type === null
            && $detail->e_resep_racikan_id === null
            && $detail->e_resep_racikan_ingredient_id === null;
    }

    /** Delete only POS billing copies; clinical RME/e-prescription sources are never written here. */
    public function removeBillingDetail(TransaksiPenjualan $trx, DetailTransaksi $detail): void
    {
        if ($detail->id_transaksi !== $trx->id_transaksi) {
            throw new RuntimeException('Item transaksi tidak ditemukan.');
        }
        if ($this->isConsultationDetail($detail, $trx)) {
            throw new RuntimeException(self::CONSULTATION_REQUIRED);
        }
        if (! $this->canRemoveBillingDetail($detail, $trx)) {
            throw new RuntimeException('Komponen racikan hanya dapat dihapus sebagai satu kelompok racikan.');
        }

        $serviceId = $detail->rme_layanan_id ?: $detail->rmeLayananMaterial?->rme_layanan_id;
        if ($serviceId !== null) {
            PosBillingExclusion::firstOrCreate([
                'id_transaksi' => $trx->id_transaksi,
                'source_type' => PosBillingExclusion::RME_SERVICE,
                'source_id' => (string) $serviceId,
            ]);
            $materialIds = \App\Models\RmeLayananMaterial::where('rme_layanan_id', $serviceId)->pluck('id');
            $trx->detailTransaksis()
                ->where(function ($query) use ($serviceId, $materialIds) {
                    $query->where('rme_layanan_id', $serviceId)
                        ->orWhereIn('rme_layanan_material_id', $materialIds);
                })
                ->delete();

            return;
        }

        if ($detail->eresep_item_id !== null) {
            $trx->prescriptionBillingQuantities()->where('eresep_item_id', $detail->eresep_item_id)->delete();
            PosBillingExclusion::firstOrCreate([
                'id_transaksi' => $trx->id_transaksi,
                'source_type' => PosBillingExclusion::PRESCRIPTION_ITEM,
                'source_id' => (string) $detail->eresep_item_id,
            ]);
        }

        $detail->delete();
    }

    private const MANUAL_UNITS = [
        'OBT004' => ['tablet' => 1, 'strip' => 10],
        'OBT009' => ['tablet' => 1, 'strip' => 15],
        'OBT010' => ['tablet' => 1, 'blister' => 10],
        'OBT011' => ['kapsul' => 1, 'strip' => 10],
        'OBT015' => ['tablet' => 1, 'strip' => 10],
        'OBT017' => ['tablet' => 1, 'strip' => 10],
        'OBT019' => ['tablet' => 1, 'strip' => 10],
        'OBT020' => ['tablet' => 1, 'strip' => 10],
        'OBT023' => ['kaplet' => 1, 'strip' => 10],
        'OBT025' => ['kaplet' => 1, 'strip' => 10],
        'OBT027' => ['tablet' => 1, 'strip' => 10],
        'OBT032' => ['tablet' => 1, 'strip' => 10],
        'OBT037' => ['tablet' => 1, 'strip' => 10],
    ];

    public function isManualOrdinary(DetailTransaksi $detail): bool
    {
        return $detail->source === 'manual' && $detail->eresep_item_id === null
            && $detail->rme_layanan_id === null && $detail->rme_layanan_material_id === null
            && $detail->racikan_component_type === null && $detail->e_resep_racikan_id === null
            && $detail->e_resep_racikan_ingredient_id === null;
    }

    /** Fail closed when approved mappings or the approved package default change. */
    public function manualUnitOptions(Item $item): array
    {
        $approved = self::MANUAL_UNITS[$item->id_item] ?? null;
        if (! $approved || $item->tipe_item !== 'obat' || ! $item->is_active) {
            return [];
        }
        $item->loadMissing('itemUnits.satuan');
        $units = $item->itemUnits;
        $defaults = $units->where('is_default', true);
        $package = array_key_last($approved);
        if ($units->count() !== count($approved) || $defaults->count() !== 1
            || $defaults->first()->satuan?->kode !== $package) {
            return [];
        }
        foreach ($approved as $code => $factor) {
            $matches = $units->filter(fn ($unit) => $unit->satuan?->kode === $code && $unit->factor_to_base === $factor);
            if ($matches->count() !== 1) {
                return [];
            }
        }

        return $approved;
    }

    public function manualUnitInfo(DetailTransaksi $detail, Item $item, string $unit): array
    {
        $unit = $this->normalizeUnit($unit);
        $options = $this->manualUnitOptions($item);
        if (! $this->isManualOrdinary($detail) || ! isset($options[$unit])) {
            throw new RuntimeException('Satuan penjualan item tidak diizinkan.');
        }

        return $this->resolveUnitInfo($item, $unit);
    }

    public function assertAggregateStock(TransaksiPenjualan $trx, Item $item, int $qty, int $factor, ?int $exceptId = null): void
    {
        if ($this->isServiceItem($item)) {
            return;
        }
        $other = $trx->detailTransaksis()->where('id_item', $item->id_item)
            ->when($exceptId !== null, fn ($query) => $query->where('id_detail', '!=', $exceptId))
            ->get()->sum(fn ($row) => $this->stockBaseQty($row, $item));
        if ($other + $this->toBaseQty($qty, $factor) > (int) $item->stok) {
            throw new RuntimeException("Stok tidak cukup untuk {$item->nama_item}.");
        }
    }

    private const STRIP_FALLBACK_SIZE = 10;

    public function isLocked(TransaksiPenjualan $trx): bool
    {
        if ($trx->finalized_at !== null || $this->hasRevenuePosting($trx)) {
            return true;
        }

        if ($trx->status_pembayaran !== 'unpaid' || $trx->pembayarans()->successful()->exists()) {
            return true;
        }

        $inProgressStatuses = ['pending', 'created', 'authorize', 'unpaid'];

        $latestQris = Pembayaran::where('id_transaksi', $trx->id_transaksi)
            ->where('metode_pembayaran', 'qris')
            ->latestAttempt()
            ->first();

        return $latestQris
            && in_array($latestQris->status_pembayaran, $inProgressStatuses, true);
    }

    public function assertEditable(TransaksiPenjualan $trx): void
    {
        $this->assertNotFinalized($trx);

        if ($this->hasRevenuePosting($trx)) {
            throw new RuntimeException('Transaksi sudah diposting dan keranjang tidak dapat diubah.');
        }

        if ($this->isLocked($trx)) {
            throw new RuntimeException('Pembayaran sudah dibuat. Batalkan/reset pembayaran dulu untuk mengubah keranjang.');
        }
    }

    public function assertNotFinalized(TransaksiPenjualan $trx): void
    {
        if ($trx->finalized_at !== null) {
            throw new RuntimeException('Transaksi sudah difinalisasi dan keranjang tidak dapat diubah atau dihapus.');
        }
    }

    public function hasRevenuePosting(TransaksiPenjualan $trx): bool
    {
        return JurnalEntry::where('ref_type', 'revenue')
            ->where('ref_id', $trx->id_transaksi)
            ->exists();
    }

    public function attachEresep(TransaksiPenjualan $trx, string $idEresep, array $selectedItemIds): int
    {
        return DB::transaction(function () use ($trx, $idEresep, $selectedItemIds) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi, null, $idEresep);

            $eresep = EResep::where('id_eresep', $idEresep)
                ->lockForUpdate()
                ->first();

            if (! $eresep || $eresep->status_eresep !== 'final') {
                throw new RuntimeException('e-Resep belum final atau tidak ditemukan.');
            }

            $this->assertEditable($trx);
            app(TransactionIdentityService::class)->inherit($trx, prescription: $eresep);

            $selectedItemIds = array_values(array_unique(array_map('intval', $selectedItemIds)));
            if ($selectedItemIds === []) {
                throw new RuntimeException('Pilih minimal 1 item e-Resep.');
            }

            $eresepItems = EResepItem::with('item')
                ->where('id_eresep', $eresep->id_eresep)
                ->whereIn('id', $selectedItemIds)
                ->get();

            if ($eresepItems->count() !== count($selectedItemIds)) {
                throw new RuntimeException('Sebagian item e-Resep tidak ditemukan.');
            }

            $added = 0;

            foreach ($eresepItems as $eItem) {
                $item = $eItem->item;
                if (! $item) {
                    throw new RuntimeException("Item resep {$eItem->id_item} tidak ditemukan.");
                }

                $exists = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                    ->where('eresep_item_id', $eItem->id)
                    ->exists();

                if ($exists) {
                    continue;
                }

                if (app(PrescriptionBillingQuantityService::class)->excluded($trx, (int) $eItem->id)) {
                    continue;
                }
                $unitInfo = app(PrescriptionBillingQuantityService::class)->resolve($trx, $eItem);
                $qty = $unitInfo['qty'];
                $available = (int) ($item->stok ?? 0);
                if (! $this->isServiceItem($item)) {
                    $currentDetails = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                        ->where('id_item', $item->id_item)
                        ->get();
                    $currentQty = $currentDetails->sum(function ($detail) use ($item) {
                        return $this->stockBaseQty($detail, $item);
                    });
                    $baseQty = $this->toBaseQty($qty, $unitInfo['factor_to_base']);
                    if ($currentQty + $baseQty > $available) {
                        throw new RuntimeException("Stok tidak cukup untuk {$item->nama_item}.");
                    }
                }
                $harga = $unitInfo['unit_price'];
                $namaSnapshot = $eItem->nama_item_snapshot ?: $item->nama_item;

                DetailTransaksi::create([
                    'id_transaksi' => $trx->id_transaksi,
                    'id_item' => $item->id_item,
                    'eresep_item_id' => $eItem->id,
                    'nama_item_snapshot' => $namaSnapshot,
                    'satuan_snapshot' => $unitInfo['unit'],
                    'qty' => $qty,
                    'harga_satuan' => $harga,
                    'subtotal' => $qty * $harga,
                    'kode_akun_pendapatan' => $unitInfo['account'],
                    'stock_factor_snapshot' => $unitInfo['frozen'] ? $unitInfo['factor_to_base'] : null,
                    'source' => 'eresep',
                ]);

                $added++;
            }

            $trx->id_eresep = $eresep->id_eresep;
            $trx->save();

            return $added;
        });
    }

    public function ensureEresepDraft(TransaksiPenjualan $trx): EResep
    {
        return DB::transaction(function () use ($trx) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi);

            $this->assertEditable($trx);
            app(TransactionIdentityService::class)->inherit($trx);

            if (! $trx->id_pasien) {
                throw new RuntimeException('Pilih pasien terlebih dahulu.');
            }

            if ($trx->id_eresep) {
                $eresep = EResep::whereKey($trx->id_eresep)->lockForUpdate()->first();
                if ($eresep) {
                    if (! $eresep->id_pasien && $trx->id_pasien) {
                        $eresep->id_pasien = $trx->id_pasien;
                        $eresep->save();
                    }
                    $trx->save();

                    return $eresep->refresh();
                }
            }

            if ($trx->id_rme) {
                $existing = EResep::where('id_rme', $trx->id_rme)->lockForUpdate()->first();
                if ($existing) {
                    app(TransactionIdentityService::class)->inherit($trx, prescription: $existing);
                    if (! $existing->id_pasien && $trx->id_pasien) {
                        $existing->id_pasien = $trx->id_pasien;
                        $existing->save();
                    }
                    $trx->id_eresep = $existing->id_eresep;
                    $trx->save();

                    return $existing->refresh();
                }
            }

            $eresep = new EResep;
            $eresep->id_eresep = $this->generateId('ERSP');
            $eresep->id_rme = $trx->id_rme;
            $eresep->id_pasien = $trx->id_pasien;
            $eresep->tgl_eresep = now()->toDateString();
            $eresep->status_eresep = 'draft';
            $eresep->source = $trx->id_rme ? 'internal' : 'external';
            if (! $trx->id_rme && $trx->id_dokter) {
                $dokter = Dokter::with('user')->whereKey($trx->id_dokter)->first();
                $eresep->external_doctor_name = $dokter?->user?->name ?? $trx->id_dokter;
            }
            $eresep->save();

            $trx->id_eresep = $eresep->id_eresep;
            $trx->save();

            return $eresep->refresh();
        });
    }

    public function addEresepItem(TransaksiPenjualan $trx, string $idItem, int $qty = 1): DetailTransaksi
    {
        return DB::transaction(function () use ($trx, $idItem, $qty) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi);

            $eresep = $this->ensureEresepDraft($trx);
            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final, tidak bisa diubah.');
            }
            if ($eresep->id_rme !== null || $eresep->source === 'internal') {
                throw new RuntimeException(self::CLINICAL_READ_ONLY);
            }
            $item = Item::whereKey($idItem)->firstOrFail();
            if ($item->id_item === RacikanPosComponentService::FEE_ITEM_ID) {
                throw new RuntimeException('Jasa Racik hanya dapat ditambahkan oleh resolusi racikan.');
            }
            $this->assertManualItemEligible($item);

            $qty = max($qty, 1);
            $available = (int) ($item->stok ?? 0);
            if (! $this->isServiceItem($item)) {
                $currentDetails = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                    ->where('id_item', $item->id_item)
                    ->get();
                $currentQty = $currentDetails->sum(function ($detail) use ($item) {
                    return $this->stockBaseQty($detail, $item);
                });
                $unitInfo = $this->defaultUnitInfo($item);
                $baseQty = $this->toBaseQty($qty, $unitInfo['factor_to_base']);
                if ($currentQty + $baseQty > $available) {
                    throw new RuntimeException("Stok tidak cukup untuk {$item->nama_item}.");
                }
            }
            $detail = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                ->where('id_item', $item->id_item)
                ->where('source', 'eresep')
                ->whereNull('rme_layanan_material_id')
                ->whereNull('e_resep_racikan_ingredient_id')
                ->whereNull('racikan_component_type')
                ->first();

            if ($detail && $detail->eresep_item_id) {
                $this->assertGenericDetailEditable($detail);
                $eItem = EResepItem::whereKey($detail->eresep_item_id)->first();
                if ($eItem) {
                    $eItem->qty = (int) $eItem->qty + $qty;
                    $eItem->save();
                }
                $unitInfo = $this->prescriptionUnitInfo($item, $eItem?->satuan_snapshot ?? $detail->satuan_snapshot);
                $detail->harga_satuan = $unitInfo['unit_price'];
                $detail->qty += $qty;
                $detail->subtotal = $detail->qty * (int) $detail->harga_satuan;
                $detail->save();

                return $detail;
            }

            $eItem = EResepItem::create([
                'id_eresep' => $eresep->id_eresep,
                'id_item' => $item->id_item,
                'nama_item_snapshot' => $item->nama_item,
                'satuan_snapshot' => $item->prescriptionUnitCode(),
                'qty' => $qty,
                'catatan_item' => 'kasir_pos',
            ]);

            $unitInfo = $this->prescriptionUnitInfo($item, $eItem->satuan_snapshot);
            $detail = DetailTransaksi::create([
                'id_transaksi' => $trx->id_transaksi,
                'id_item' => $item->id_item,
                'eresep_item_id' => $eItem->id,
                'nama_item_snapshot' => $item->nama_item,
                'satuan_snapshot' => $unitInfo['unit'],
                'qty' => $qty,
                'harga_satuan' => $unitInfo['unit_price'],
                'subtotal' => $qty * (int) $unitInfo['unit_price'],
                'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                'source' => 'eresep',
            ]);

            return $detail;
        });
    }

    public function removeEresepDetail(TransaksiPenjualan $trx, int $detailId): void
    {
        DB::transaction(function () use ($trx, $detailId) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi);
            $this->assertEditable($trx);

            $detail = DetailTransaksi::whereKey($detailId)
                ->where('id_transaksi', $trx->id_transaksi)
                ->where('source', 'eresep')
                ->first();

            if (! $detail) {
                return;
            }
            $this->removeBillingDetail($trx, $detail);
        });
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }

    public function resolveUnitInfo(Item $item, ?string $unit = null): array
    {
        if ($this->isServiceItem($item)) {
            return [
                'unit' => $item->sellingUnitCode() ?: $this->normalizeUnit($unit ?: 'jasa'),
                'unit_price' => (int) $item->harga_default,
                'factor_to_base' => 1,
            ];
        }
        $item->loadMissing('itemUnits.satuan');
        if ($item->relationLoaded('itemUnits') && $item->itemUnits->isNotEmpty()) {
            $defaultUnit = $item->sellingUnit() ?: $item->itemUnits->first();
            $selectedUnit = null;
            if ($unit) {
                $normalized = $this->normalizeUnit($unit);
                $selectedUnit = $item->itemUnits->first(function ($unitOption) use ($normalized) {
                    return $this->normalizeUnit($unitOption->satuan?->kode ?? '') === $normalized;
                });
            }
            $selectedUnit = $selectedUnit ?: $defaultUnit;
            $unitCode = $this->normalizeUnit($selectedUnit?->satuan?->kode ?? $defaultUnit?->satuan?->kode ?? ($unit ?: 'unit'));
            $factorSelected = max(1, (int) ($selectedUnit?->factor_to_base ?? 1));
            $factorDefault = max(1, (int) ($defaultUnit?->factor_to_base ?? 1));
            $unitPrice = (int) round(((int) $item->harga_default) * $factorSelected / $factorDefault);

            return [
                'unit' => $unitCode,
                'unit_price' => $unitPrice,
                'factor_to_base' => $factorSelected,
            ];
        }

        // Legacy items without item_units use the stored item unit as their
        // sole selling unit. Do not infer a conversion from the item name.
        return [
            'unit' => $this->normalizeUnit($item->satuan ?: ($unit ?: 'item')),
            'unit_price' => (int) $item->harga_default,
            'factor_to_base' => 1,
        ];
    }

    /** Resolve the one authoritative selling unit for ordinary POS sales. */
    public function defaultUnitInfo(Item $item): array
    {
        if ($this->isServiceItem($item)) {
            return [
                'unit' => $item->sellingUnitCode() ?: 'jasa',
                'unit_price' => (int) $item->harga_default,
                'factor_to_base' => 1,
            ];
        }

        $item->loadMissing('itemUnits.satuan');
        $defaultUnit = $item->sellingUnit() ?: $item->itemUnits->first();

        return [
            'unit' => $this->normalizeUnit($defaultUnit?->satuan?->kode ?? ($item->satuan ?: 'item')),
            'unit_price' => (int) $item->harga_default,
            'factor_to_base' => max(1, (int) ($defaultUnit?->factor_to_base ?? 1)),
        ];
    }

    /**
     * Preserve an e-prescription's unit snapshot while resolving only a
     * known item-specific stock factor. Unknown historical snapshots use a
     * conservative factor of one and retain the recorded unit label.
     */
    public function prescriptionUnitInfo(Item $item, ?string $snapshot): array
    {
        $snapshot = $this->normalizeUnit((string) ($snapshot ?: ''));
        $default = $this->defaultUnitInfo($item);

        if ($snapshot === '') {
            return $default;
        }

        $item->loadMissing('itemUnits.satuan');
        $configured = $item->itemUnits->first(function ($unit) use ($snapshot) {
            return $this->normalizeUnit($unit->satuan?->kode ?? '') === $snapshot;
        });

        if ($configured) {
            $selling = $item->sellingUnit();
            $sellingFactor = max(1, (int) ($selling?->factor_to_base ?? $default['factor_to_base']));
            $unitFactor = max(1, (int) $configured->factor_to_base);

            return [
                'unit' => $snapshot,
                'unit_price' => (int) round((int) $item->harga_default * $unitFactor / $sellingFactor),
                'factor_to_base' => $unitFactor,
            ];
        }

        return [
            'unit' => $snapshot,
            // e_resep_items does not store a historical per-unit price. Keep
            // the item's current authoritative price rather than fabricating
            // a conversion when master data changed after prescribing.
            'unit_price' => (int) $item->harga_default,
            'factor_to_base' => max(1, (int) ($configured?->factor_to_base ?? 1)),
        ];
    }

    public function isDefaultUnit(Item $item, string $unit): bool
    {
        return $this->normalizeUnit($unit) === $this->defaultUnitInfo($item)['unit'];
    }

    public function convertQtyForUnitChange(int $qty, string $from, string $to, int $stripSize): int
    {
        $from = $this->normalizeUnit($from);
        $to = $this->normalizeUnit($to);

        if ($stripSize <= 1 || $from === $to) {
            return $qty;
        }

        if ($from === 'strip' && $to === 'tablet') {
            return $qty * $stripSize;
        }
        if ($from === 'tablet' && $to === 'strip') {
            return max(1, (int) ceil($qty / $stripSize));
        }

        return $qty;
    }

    public function toBaseQty(int $qty, int $factorToBase): int
    {
        $factorToBase = max(1, $factorToBase);

        return $qty * $factorToBase;
    }

    /** Resolved clinical billing and intentional prescription quantities freeze their stock factors. */
    public function stockBaseQty(DetailTransaksi $detail, Item $item): int
    {
        if ($detail->rme_layanan_material_id !== null || in_array($detail->racikan_component_type, ['ingredient', 'packaging'], true)) {
            if ($detail->stock_factor_snapshot === null || $detail->stock_factor_snapshot < 1 || $detail->qty < 1) {
                throw new RuntimeException($detail->rme_layanan_material_id !== null
                    ? 'Resolusi stok material RME tidak valid.' : 'Resolusi stok bahan racikan tidak valid.');
            }

            return $this->toBaseQty($detail->qty, $detail->stock_factor_snapshot);
        }
        if (($this->isManualOrdinary($detail) || ($detail->source === 'eresep' && $detail->eresep_item_id !== null))
            && $detail->stock_factor_snapshot !== null) {
            if ($detail->stock_factor_snapshot < 1 || $detail->qty < 1) {
                throw new RuntimeException('Snapshot stok item tidak valid.');
            }

            return $this->toBaseQty($detail->qty, $detail->stock_factor_snapshot);
        }
        $info = $this->resolveUnitInfo($item, $detail->satuan_snapshot ?? $item->satuan);

        return $this->toBaseQty((int) $detail->qty, $info['factor_to_base']);
    }

    public function assertGenericDetailEditable(DetailTransaksi $detail): void
    {
        if ($this->isClinicalDetail($detail)) {
            throw new RuntimeException(self::CLINICAL_READ_ONLY);
        }
    }

    private function unitFactor(string $unit, int $stripSize): int
    {
        $unit = $this->normalizeUnit($unit);
        if (in_array($unit, ['strip', 'blister'], true) && $stripSize > 1) {
            return $stripSize;
        }
        if (in_array($unit, ['tablet', 'kaplet', 'kapsul'], true)) {
            return 1;
        }

        return 1;
    }

    private function deriveBasePrice(int $hargaDefault, string $defaultUnit, int $stripSize): int
    {
        $factor = $this->unitFactor($defaultUnit, $stripSize);
        if ($factor <= 1) {
            return $hargaDefault;
        }

        return (int) round($hargaDefault / $factor);
    }

    private function computeDisplayPrice(int $basePrice, string $selectedUnit, int $stripSize): int
    {
        $factor = $this->unitFactor($selectedUnit, $stripSize);

        return $basePrice * $factor;
    }

    public function computeLineSubtotal(int $unitPrice, int $qty): int
    {
        return $unitPrice * $qty;
    }

    private function normalizeUnit(string $unit): string
    {
        return strtolower(trim($unit));
    }

    private function resolveStripSize(Item $item): int
    {
        if ($this->isServiceItem($item)) {
            return 1;
        }
        $name = strtoupper((string) $item->nama_item);
        if (preg_match('/STRIP\\s*(\\d+)/', $name, $matches)) {
            $size = (int) $matches[1];

            return $size > 0 ? $size : self::STRIP_FALLBACK_SIZE;
        }

        if (str_contains($name, 'STRIP')) {
            return self::STRIP_FALLBACK_SIZE;
        }

        return 1;
    }

    public function isStripConvertible(Item $item): bool
    {
        return $this->resolveStripSize($item) > 1;
    }

    public function isServiceItem(Item $item): bool
    {
        return $item->tipe_item === 'jasa' || str_starts_with((string) $item->id_item, 'JSA');
    }
}
