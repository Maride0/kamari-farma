<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coa extends Model
{
    use HasFactory;

    public const MASTER_SORTS = [
        'code_asc' => 'Kode akun: rendah → tinggi',
        'code_desc' => 'Kode akun: tinggi → rendah',
        'type_asc' => 'Jenis akun: A–Z',
        'type_desc' => 'Jenis akun: Z–A',
        'header_asc' => 'Header akun: A–Z',
        'header_desc' => 'Header akun: Z–A',
        'status_asc' => 'Status: Aktif → Nonaktif',
        'status_desc' => 'Status: Nonaktif → Aktif',
    ];

    /** Master-page filtering only; accounting queries do not use this scope. */
    public function scopeForMasterList(Builder $query, array $filters): Builder
    {
        if (filled($filters['q'] ?? null)) {
            $query->where(fn ($q) => $q->where('kode_akun', 'like', '%'.$filters['q'].'%')
                ->orWhere('nama_akun', 'like', '%'.$filters['q'].'%'));
        }
        if (filled($filters['kode_akun'] ?? null)) {
            $query->where('kode_akun', 'like', '%'.$filters['kode_akun'].'%');
        }
        foreach (['tipe', 'status'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }
        if (($filters['header_id'] ?? null) === 'unassigned') {
            $query->whereNull('header_id');
        } elseif (filled($filters['header_id'] ?? null)) {
            $query->where('header_id', $filters['header_id']);
        }

        $sort = $filters['sort'] ?? 'code_asc';
        [$column, $direction] = explode('_', isset(self::MASTER_SORTS[$sort]) ? $sort : 'code_asc');
        if ($column === 'header') {
            $query->orderByRaw("COALESCE((SELECT name FROM coa_headers WHERE coa_headers.id = coas.header_id), coas.header_akun, '') ".$direction);
        } else {
            $query->orderBy(['code' => 'kode_akun', 'type' => 'tipe', 'status' => 'status'][$column], $direction);
        }

        return $query->orderBy('kode_akun');
    }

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
