<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\CoaOpeningBalance;

class Coa extends Model
{
    use HasFactory;

    protected $primaryKey = 'kode_akun';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'kode_akun',
        'nama_akun',
        'tipe',
        'header_akun',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'kode_akun_pendapatan', 'kode_akun');
    }

    public function detailTransaksis(): HasMany
    {
        return $this->hasMany(DetailTransaksi::class, 'kode_akun_pendapatan', 'kode_akun');
    }

    public function jurnalEntries(): HasMany
    {
        return $this->hasMany(JurnalEntry::class, 'kode_akun', 'kode_akun');
    }

    public function openingBalances(): HasMany
    {
        return $this->hasMany(CoaOpeningBalance::class, 'kode_akun', 'kode_akun');
    }
}
