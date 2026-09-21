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
    ];

    protected $casts = [
        'qty' => 'decimal:3',
        'urutan' => 'integer',
    ];

    public function racikan(): BelongsTo
    {
        return $this->belongsTo(EResepRacikan::class, 'id_racikan', 'id_racikan');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }
}
