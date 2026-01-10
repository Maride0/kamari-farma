<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EResep extends Model
{
    public function rme(): BelongsTo
    {
        return $this->belongsTo(Rme::class, 'id_rme', 'id_rme');
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class, 'id_pasien', 'id_pasien');
    }
}
