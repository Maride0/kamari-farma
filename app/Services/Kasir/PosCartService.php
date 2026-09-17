<?php

namespace App\Services\Kasir;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\JurnalEntry;
use App\Models\Pembayaran;
use App\Models\TransaksiPenjualan;
use App\Services\TransactionIdentityService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Illuminate\Support\Str;

class PosCartService
{
    private const STRIP_FALLBACK_SIZE = 10;

    public function isLocked(TransaksiPenjualan $trx): bool
    {
        if ($this->hasRevenuePosting($trx)) {
            return true;
        }

        if ($trx->status_pembayaran !== 'unpaid') {
            return true;
        }

        $inProgressStatuses = ['pending', 'created', 'authorize', 'unpaid'];

        $latestQris = Pembayaran::where('id_transaksi', $trx->id_transaksi)
            ->where('metode_pembayaran', 'qris')
            ->latest('created_at')
            ->first();

        return $latestQris
            && in_array($latestQris->status_pembayaran, $inProgressStatuses, true);
    }

    public function assertEditable(TransaksiPenjualan $trx): void
    {
        if ($this->hasRevenuePosting($trx)) {
            throw new RuntimeException('Transaksi sudah diposting dan keranjang tidak dapat diubah.');
        }

        if ($this->isLocked($trx)) {
            throw new RuntimeException('Pembayaran sudah dibuat. Batalkan/reset pembayaran dulu untuk mengubah keranjang.');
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
            $trx = TransaksiPenjualan::whereKey($trx->id_transaksi)
                ->lockForUpdate()
                ->firstOrFail();

            $eresep = EResep::where('id_eresep', $idEresep)
                ->lockForUpdate()
                ->first();

            if (! $eresep || $eresep->status_eresep !== 'final') {
                throw new RuntimeException('e-Resep belum final atau tidak ditemukan.');
            }

            $this->assertEditable($trx);
            app(TransactionIdentityService::class)->inherit($trx, prescription: $eresep);

            if ($trx->id_eresep) {
                $trx->save();

                return 0;
            }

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

                $qty = max((int) ($eItem->qty ?? 1), 1);
                $available = (int) ($item->stok ?? 0);
                $unitInfo = $this->resolveUnitInfo($item, null);
                if (! $this->isServiceItem($item)) {
                    $currentDetails = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                        ->where('id_item', $item->id_item)
                        ->get();
                    $currentQty = $currentDetails->sum(function ($detail) use ($item) {
                        $unitInfo = $this->resolveUnitInfo($item, $detail->satuan_snapshot ?? $item->satuan);
                        return $this->toBaseQty((int) $detail->qty, $unitInfo['factor_to_base']);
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
                    'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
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
            $trx = TransaksiPenjualan::whereKey($trx->id_transaksi)
                ->lockForUpdate()
                ->firstOrFail();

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

            $eresep = new EResep();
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
            $trx = TransaksiPenjualan::whereKey($trx->id_transaksi)
                ->lockForUpdate()
                ->firstOrFail();

            $eresep = $this->ensureEresepDraft($trx);
            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final, tidak bisa diubah.');
            }
            $item = Item::whereKey($idItem)->firstOrFail();

            $qty = max($qty, 1);
            $available = (int) ($item->stok ?? 0);
            if (! $this->isServiceItem($item)) {
                $currentDetails = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                    ->where('id_item', $item->id_item)
                    ->get();
                $currentQty = $currentDetails->sum(function ($detail) use ($item) {
                    $unitInfo = $this->resolveUnitInfo($item, $detail->satuan_snapshot ?? $item->satuan);
                    return $this->toBaseQty((int) $detail->qty, $unitInfo['factor_to_base']);
                });
                $unitInfo = $this->resolveUnitInfo($item, null);
                $baseQty = $this->toBaseQty($qty, $unitInfo['factor_to_base']);
                if ($currentQty + $baseQty > $available) {
                    throw new RuntimeException("Stok tidak cukup untuk {$item->nama_item}.");
                }
            }
            $detail = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                ->where('id_item', $item->id_item)
                ->where('source', 'eresep')
                ->first();

            if ($detail && $detail->eresep_item_id) {
                $eItem = EResepItem::whereKey($detail->eresep_item_id)->first();
                if ($eItem) {
                    $eItem->qty = (int) $eItem->qty + $qty;
                    $eItem->save();
                }
                $unitInfo = $this->resolveUnitInfo($item, $detail->satuan_snapshot ?? $item->satuan);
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

            $unitInfo = $this->resolveUnitInfo($item, null);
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
            $detail = DetailTransaksi::whereKey($detailId)
                ->where('id_transaksi', $trx->id_transaksi)
                ->where('source', 'eresep')
                ->first();

            if (! $detail) {
                return;
            }
            $detail->delete();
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
                'unit' => $this->normalizeUnit($unit ?: $item->satuan ?: 'item'),
                'unit_price' => (int) $item->harga_default,
                'factor_to_base' => 1,
            ];
        }
        $item->loadMissing('itemUnits.satuan');
        if ($item->relationLoaded('itemUnits') && $item->itemUnits->isNotEmpty()) {
            $defaultUnit = $item->itemUnits->firstWhere('is_default', true) ?: $item->itemUnits->first();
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

        $stripSize = $this->resolveStripSize($item);
        $defaultUnit = $this->normalizeUnit($item->satuan ?: 'item');
        $normalizedUnit = $this->normalizeUnit($unit ?: $defaultUnit);
        if (! $unit && $stripSize > 1 && $this->unitFactor($defaultUnit, $stripSize) > 1) {
            $normalizedUnit = $defaultUnit;
        }
        $basePrice = $this->deriveBasePrice((int) $item->harga_default, $defaultUnit, $stripSize);
        $price = $this->computeDisplayPrice($basePrice, $normalizedUnit, $stripSize);

        return [
            'unit' => $normalizedUnit,
            'unit_price' => $price,
            'factor_to_base' => $this->unitFactor($normalizedUnit, $stripSize),
        ];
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
