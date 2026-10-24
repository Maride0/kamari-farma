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
        'kewajiban' => 'Kewajiban',
        'ekuitas' => 'Ekuitas',
        'pendapatan' => 'Pendapatan',
        'beban' => 'Beban',
    ];

    // Subcategory codes are header identities, never posting account codes.
    public const DEFINITIONS = [
        '11' => ['name' => 'Kas', 'type' => 'aset', 'normal_balance' => 'D'],
        '12' => ['name' => 'Piutang', 'type' => 'aset', 'normal_balance' => 'D'],
        '13' => ['name' => 'Persediaan', 'type' => 'aset', 'normal_balance' => 'D'],
        '21' => ['name' => 'Utang', 'type' => 'kewajiban', 'normal_balance' => 'K'],
        '31' => ['name' => 'Modal', 'type' => 'ekuitas', 'normal_balance' => 'K'],
        '41' => ['name' => 'Pendapatan Penjualan', 'type' => 'pendapatan', 'normal_balance' => 'K'],
        '42' => ['name' => 'Pendapatan Jasa', 'type' => 'pendapatan', 'normal_balance' => 'K'],
        '51' => ['name' => 'Beban Operasional', 'type' => 'beban', 'normal_balance' => 'D'],
    ];

    public const CANONICAL_HEADERS = [
        '111' => '11', '112' => '11', '113' => '11',
        '212' => '21', '213' => '21',
        '411' => '41', '412' => '42', '413' => '42', '414' => '41',
        '415' => '42', '416' => '41', '417' => '41', '418' => '42',
        '511' => '51', '521' => '51',
    ];

    public static function codesForType(mixed $type): array
    {
        return array_keys(array_filter(self::DEFINITIONS, fn ($header) => $header['type'] === $type));
    }

    public function accountType(): ?string
    {
        return self::DEFINITIONS[$this->code]['type'] ?? null;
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
