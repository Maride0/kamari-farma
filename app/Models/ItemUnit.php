<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemUnit extends Model
{
    protected $fillable = [
        'id_item',
        'satuan_id',
        'factor_to_base',
        'is_default',
    ];

    protected $casts = [
        'factor_to_base' => 'integer',
        'is_default' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(fn (ItemUnit $unit) => app(\App\Services\MedicineStrengthService::class)->guardUnitMutation($unit));
        static::deleting(fn (ItemUnit $unit) => app(\App\Services\MedicineStrengthService::class)->guardUnitMutation($unit, true));
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }

    public function satuan(): BelongsTo
    {
        return $this->belongsTo(Satuan::class, 'satuan_id');
    }
}
