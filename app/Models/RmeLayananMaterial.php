<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    /** POS references are intended for finalized RME sources only; claimed rows may be replaced. */
    public function detailTransaksis(): HasMany
    {
        return $this->hasMany(DetailTransaksi::class, 'rme_layanan_material_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }
}
