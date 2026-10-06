<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RacikanPosGroup extends Model
{
    protected $fillable = [
        'id_transaksi', 'e_resep_racikan_id', 'is_removed',
        'packaging_required', 'packaging_resolved_at', 'ingredients_resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'is_removed' => 'boolean', 'packaging_required' => 'boolean',
            'packaging_resolved_at' => 'datetime', 'ingredients_resolved_at' => 'datetime',
        ];
    }

    public function racikan(): BelongsTo
    {
        return $this->belongsTo(EResepRacikan::class, 'e_resep_racikan_id', 'id_racikan');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(TransaksiPenjualan::class, 'id_transaksi', 'id_transaksi');
    }
}
