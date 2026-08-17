<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoaHeader extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'normal_balance',
    ];

    public function coas(): HasMany
    {
        return $this->hasMany(Coa::class, 'header_id', 'id');
    }
}
