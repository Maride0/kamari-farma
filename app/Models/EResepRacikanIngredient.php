<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EResepRacikanIngredient extends Model
{
    protected $table = 'e_resep_racikan_ingredients';

    protected $fillable = [
        'id_racikan',
        'id_item',
        'nama_item_snapshot',
        'satuan_snapshot',
        'qty',
        'dosis',
        'catatan_item',
        'urutan',
        'dose_value', 'dose_unit', 'strength_value_snapshot', 'strength_unit_snapshot', 'strength_denominator_snapshot',
    ];

    protected $casts = [
        'qty' => 'decimal:12',
        'dose_value' => 'decimal:6',
        'strength_value_snapshot' => 'decimal:6',
        'urutan' => 'integer',
    ];

    public const STRUCTURED_FIELDS = ['dose_value', 'dose_unit', 'strength_value_snapshot', 'strength_unit_snapshot', 'strength_denominator_snapshot'];

    protected static function booted(): void
    {
        static::saving(fn (self $row) => app(\App\Services\RacikanDoseCalculator::class)->validateSnapshot($row));
    }

    public function isStructuredDose(): bool
    {
        return collect(self::STRUCTURED_FIELDS)->every(fn ($field) => $this->$field !== null);
    }

    public function isLegacyManual(): bool
    {
        return collect(self::STRUCTURED_FIELDS)->every(fn ($field) => $this->$field === null);
    }

    public function getQtyAttribute($value): ?string
    {
        if ($value === null) return null;

        return (string) \Brick\Math\BigDecimal::of((string) $value)->toScale($this->isLegacyManual() ? 3 : 12, \Brick\Math\RoundingMode::HALF_UP);
    }

    public function racikan(): BelongsTo
    {
        return $this->belongsTo(EResepRacikan::class, 'id_racikan', 'id_racikan');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }
}
