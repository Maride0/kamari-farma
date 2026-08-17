<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\CoaOpeningBalance;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'status',
        'header_akun',
        'header_id',
        'normal_balance_override',
    ];

    protected $attributes = [
        'status' => 'aktif',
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

    public function header(): BelongsTo
    {
        return $this->belongsTo(CoaHeader::class, 'header_id', 'id');
    }

    public function normalBalance(): string
    {
        $override = $this->normal_balance_override;
        if ($override === 'K' || $override === 'D') {
            return $override;
        }

        $balance = $this->header?->normal_balance;
        if ($balance === 'K' || $balance === 'D') {
            return $balance;
        }

        if (in_array($this->tipe, ['kewajiban', 'ekuitas', 'pendapatan'], true)) {
            return 'K';
        }

        return 'D';
    }
}
