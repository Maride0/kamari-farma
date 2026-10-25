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
        'manual_pos_allowed',
        'strength_value',
        'strength_unit',
        'strength_denominator_unit',
        'dose_calculation_enabled',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'manual_pos_allowed' => 'boolean',
        'strength_value' => 'decimal:6',
        'dose_calculation_enabled' => 'boolean',
        'harga_default' => 'integer',
        'stok' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (Item $item) {
            $fields = \App\Services\MedicineStrengthService::FIELDS;
            if (! $item->exists || $item->isDirty(array_merge($fields, ['tipe_item', 'is_active']))) {
                $values = app(\App\Services\MedicineStrengthService::class)->validate($item);
                // Legacy inserts need not explicitly write the nullable/default columns.
                if (array_intersect($fields, array_keys($item->getAttributes()))) {
                    $item->forceFill($values);
                }
            }
        });
    }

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

    /** Current master unit used for new billing snapshots. */
    public function sellingUnitCode(): ?string
    {
        $code = trim((string) ($this->sellingUnit()?->satuan?->kode ?? ''));
        if ($code === '') {
            $code = trim((string) $this->satuan);
        }

        return $code !== '' ? strtolower($code) : null;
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
