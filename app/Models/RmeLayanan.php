<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RmeLayanan extends Model
{
    protected $fillable = [
        'id_rme',
        'id_item',
        'jenis_layanan',
        'nama_layanan',
        'qty',
        'tarif',
        'kode_akun_pendapatan_snapshot',
        'catatan',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'tarif' => 'integer',
        ];
    }

    public function rme(): BelongsTo
    {
        return $this->belongsTo(Rme::class, 'id_rme', 'id_rme');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(RmeLayananMaterial::class, 'rme_layanan_id')
            ->orderBy('urutan')
            ->orderBy('id');
    }
}
