<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    protected $primaryKey = 'id_item';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_item',
        'nama_item',
        'tipe_item',
        'satuan',
        'harga_default',
        'stok',
        'kode_akun_pendapatan',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'harga_default' => 'integer',
        'stok' => 'integer',
    ];

    public function akunPendapatan(): BelongsTo
    {
        return $this->belongsTo(Coa::class, 'kode_akun_pendapatan', 'kode_akun');
    }

    public function detailTransaksis(): HasMany
    {
        return $this->hasMany(DetailTransaksi::class, 'id_item', 'id_item');
    }

    public function itemUnits(): HasMany
    {
        return $this->hasMany(ItemUnit::class, 'id_item', 'id_item');
    }

    public function rmeLayananMaterials(): HasMany
    {
        return $this->hasMany(RmeLayananMaterial::class, 'id_item', 'id_item');
    }

    public function baseUnit(): ?ItemUnit
    {
        $this->loadMissing('itemUnits.satuan');

        return $this->itemUnits
            ->filter(fn (ItemUnit $unit) => (int) $unit->factor_to_base === 1)
            ->sortBy('id')
            ->first();
    }

    public function sellingUnit(): ?ItemUnit
    {
        $this->loadMissing('itemUnits.satuan');

        return $this->itemUnits
            ->filter(fn (ItemUnit $unit) => (bool) $unit->is_default)
            ->sortBy('id')
            ->first();
    }

    public function prescriptionUnitCode(): ?string
    {
        $unit = $this->baseUnit();

        return $unit?->satuan?->kode ?: $this->satuan;
    }

    /**
     * Return the master-selected Satuan Utama for clinical material usage.
     *
     * Unlike prescriptionUnitCode(), this intentionally does not fall back to
     * the legacy items.satuan value: a new material requires a valid default
     * ItemUnit managed by the Item master.
     */
    public function materialUnitCode(): ?string
    {
        $unit = $this->sellingUnit();
        $code = trim((string) ($unit?->satuan?->kode ?? ''));

        return $code !== '' ? $code : null;
    }
}
