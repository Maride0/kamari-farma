<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dokter extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_dokter';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_dokter',
        'user_id',
        'nomor_str',
        'nomor_izin_praktik',
        'spesialisasi',
        'jadwal_praktek',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rmes(): HasMany
    {
        return $this->hasMany(Rme::class, 'id_dokter', 'id_dokter');
    }

    public function transaksiPenjualans(): HasMany
    {
        return $this->hasMany(TransaksiPenjualan::class, 'id_dokter', 'id_dokter');
    }
}
