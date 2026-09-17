<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EResepItem extends Model
{
    protected $fillable = [
        'id_eresep',
        'id_item',
        'nama_item_snapshot',
        'satuan_snapshot',
        'qty',
        'dosis',
        'aturan_pakai',
        'catatan_item',
    ];

    protected $casts = [
        'qty' => 'integer',
    ];

    public function eresep(): BelongsTo
    {
        return $this->belongsTo(EResep::class, 'id_eresep', 'id_eresep');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }
}
