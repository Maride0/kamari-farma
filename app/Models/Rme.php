<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Rme extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_rme';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_rme',
        'id_pasien',
        'id_dokter',
        'tgl_kunjungan',
        'keluhan',
        'pemeriksaan',
        'assessment',
        'diagnosis',
        'tindakan',
        'status_rme',
    ];

    protected function casts(): array
    {
        return [
            'tgl_kunjungan' => 'date',
        ];
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class, 'id_pasien', 'id_pasien');
    }

    public function dokter(): BelongsTo
    {
        return $this->belongsTo(Dokter::class, 'id_dokter', 'id_dokter');
    }

    public function eResep(): HasOne
    {
        return $this->hasOne(EResep::class, 'id_rme', 'id_rme');
    }

    public function transaksiPenjualans(): HasMany
    {
        return $this->hasMany(TransaksiPenjualan::class, 'id_rme', 'id_rme');
    }
}
