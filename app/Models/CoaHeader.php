<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CoaHeader extends Model
{
    use HasFactory;

    public const TYPE_OPTIONS = [
        'aset' => 'Aset',
        'kewajiban' => 'Kewajiban (Liabilitas)',
        'ekuitas' => 'Ekuitas',
        'pendapatan' => 'Pendapatan',
        'beban' => 'Beban',
    ];

    // Existing master header codes define the taxonomy; names are display labels.
    public const TYPES_BY_CODE = [
        '1' => 'aset', '2' => 'kewajiban', '3' => 'ekuitas',
        '4' => 'pendapatan', '5' => 'beban',
    ];

    public static function codesForType(mixed $type): array
    {
        return array_keys(array_filter(self::TYPES_BY_CODE, fn ($value) => $value === $type));
    }

    public function accountType(): ?string
    {
        return self::TYPES_BY_CODE[$this->code] ?? null;
    }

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
