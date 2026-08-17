<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RmeLayanan extends Model
{
    protected $fillable = [
        'id_rme',
        'jenis_layanan',
        'nama_layanan',
        'qty',
        'tarif',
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
}
