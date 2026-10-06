<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DetailTransaksi extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_detail';

    protected $fillable = [
        'id_transaksi',
        'id_item',
        'eresep_item_id',
        'e_resep_racikan_ingredient_id',
        'e_resep_racikan_id',
        'racikan_component_type',
        'stock_factor_snapshot',
        'item_type_snapshot',
        'billing_resolution',
        'rme_layanan_id',
        'rme_layanan_material_id',
        'nama_item_snapshot',
        'satuan_snapshot',
        'qty',
        'harga_satuan',
        'subtotal',
        'kode_akun_pendapatan',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'harga_satuan' => 'integer',
            'subtotal' => 'integer',
            'stock_factor_snapshot' => 'integer',
            'racikan_fee_slot' => 'integer',
        ];
    }

    public function transaksiPenjualan(): BelongsTo
    {
        return $this->belongsTo(TransaksiPenjualan::class, 'id_transaksi', 'id_transaksi');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }

    public function eResepItem(): BelongsTo
    {
        return $this->belongsTo(EResepItem::class, 'eresep_item_id');
    }

    public function rmeLayanan(): BelongsTo
    {
        return $this->belongsTo(RmeLayanan::class, 'rme_layanan_id');
    }

    public function rmeLayananMaterial(): BelongsTo
    {
        return $this->belongsTo(RmeLayananMaterial::class, 'rme_layanan_material_id');
    }

    public function racikanIngredient(): BelongsTo
    {
        return $this->belongsTo(EResepRacikanIngredient::class, 'e_resep_racikan_ingredient_id');
    }

    public function packagingRacikan(): BelongsTo
    {
        return $this->belongsTo(EResepRacikan::class, 'e_resep_racikan_id', 'id_racikan');
    }

    public function akunPendapatan(): BelongsTo
    {
        return $this->belongsTo(Coa::class, 'kode_akun_pendapatan', 'kode_akun');
    }
}
