<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RmeLayananMaterial extends Model
{
    protected $fillable = [
        'rme_layanan_id',
        'id_item',
        'nama_item_snapshot',
        'qty',
        'satuan_snapshot',
        'catatan',
        'urutan',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'urutan' => 'integer',
        ];
    }

    public function rmeLayanan(): BelongsTo
    {
        return $this->belongsTo(RmeLayanan::class, 'rme_layanan_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }
}
