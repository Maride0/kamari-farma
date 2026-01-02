<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Kasir extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_kasir';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_kasir',
        'user_id',
        'shift_jaga',
        'active_transaksi_id',
    ];

    protected function casts(): array
    {
        return [
            'shift_jaga' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaksiPenjualans(): HasMany
    {
        return $this->hasMany(TransaksiPenjualan::class, 'id_kasir', 'id_kasir');
    }
}
