<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EResep extends Model
{
    protected $primaryKey = 'id_eresep';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $casts = [
        'tgl_eresep' => 'date',
    ];
    protected $fillable = [
        'id_eresep',
        'id_pasien',
        'id_rme',
        'tgl_eresep',
        'catatan',
    ];

    public function rme(): BelongsTo
    {
        return $this->belongsTo(Rme::class, 'id_rme', 'id_rme');
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class, 'id_pasien', 'id_pasien');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EResepItem::class, 'id_eresep', 'id_eresep');
    }

    public function racikans(): HasMany
    {
        return $this->hasMany(EResepRacikan::class, 'id_eresep', 'id_eresep')
            ->orderBy('urutan')
            ->orderBy('id_racikan');
    }

    public function pharmacyQueues(): HasMany
    {
        return $this->hasMany(PrescriptionPickupQueue::class, 'id_eresep', 'id_eresep');
    }
}
