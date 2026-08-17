<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Satuan extends Model
{
    protected $fillable = [
        'kode',
        'nama',
    ];

    public function itemUnits(): HasMany
    {
        return $this->hasMany(ItemUnit::class, 'satuan_id');
    }
}
