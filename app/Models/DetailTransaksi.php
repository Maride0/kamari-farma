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
        'rme_layanan_id',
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

    public function akunPendapatan(): BelongsTo
    {
        return $this->belongsTo(Coa::class, 'kode_akun_pendapatan', 'kode_akun');
    }
}
