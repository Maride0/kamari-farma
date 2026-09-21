<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pasien extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_pasien';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_pasien',
        'no_rm',
        'nama_pasien',
        'nik',
        'tgl_lahir',
        'jenis_kelamin',
        'alamat',
        'no_telp',
        'alergi',
    ];

    protected function casts(): array
    {
        return [
            'tgl_lahir' => 'date',
        ];
    }

    public function rmes(): HasMany
    {
        return $this->hasMany(Rme::class, 'id_pasien', 'id_pasien');
    }

    public function visitRegistrations(): HasMany
    {
        return $this->hasMany(VisitRegistration::class, 'id_pasien', 'id_pasien');
    }

    public function eReseps(): HasMany
    {
        return $this->hasMany(EResep::class, 'id_pasien', 'id_pasien');
    }

    public function transaksiPenjualans(): HasMany
    {
        return $this->hasMany(TransaksiPenjualan::class, 'id_pasien', 'id_pasien');
    }
}
