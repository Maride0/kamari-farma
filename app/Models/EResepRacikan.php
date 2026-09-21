<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EResepRacikan extends Model
{
    protected $primaryKey = 'id_racikan';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_racikan',
        'id_eresep',
        'nama_racikan',
        'qty_hasil',
        'satuan_hasil_snapshot',
        'aturan_pakai',
        'catatan',
        'urutan',
    ];

    protected $casts = [
        'qty_hasil' => 'decimal:3',
        'urutan' => 'integer',
    ];

    public function eresep(): BelongsTo
    {
        return $this->belongsTo(EResep::class, 'id_eresep', 'id_eresep');
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(EResepRacikanIngredient::class, 'id_racikan', 'id_racikan')
            ->orderBy('urutan')
            ->orderBy('id');
    }
}
