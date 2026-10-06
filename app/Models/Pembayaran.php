<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pembayaran extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_pembayaran';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_pembayaran',
        'id_transaksi',
        'tgl_pembayaran',
        'metode_pembayaran',
        'status_pembayaran',
        'gross_amount',
        'fee_mdr',
        'net_amount',
        'order_id',
        'gateway_transaction_id',
        'snap_token',
    ];

    protected function casts(): array
    {
        return [
            'tgl_pembayaran' => 'datetime',
            'gross_amount' => 'integer',
            'fee_mdr' => 'integer',
            'net_amount' => 'integer',
        ];
    }

    public function transaksiPenjualan(): BelongsTo
    {
        return $this->belongsTo(TransaksiPenjualan::class, 'id_transaksi', 'id_transaksi');
    }

    public function scopeLatestAttempt(Builder $query): Builder
    {
        // Timestamps have second precision. A replacement created in the same
        // second as a retired attempt must win the tie for display/recovery.
        return $query->latest('created_at')
            ->orderByRaw("CASE WHEN status_pembayaran IN ('expired', 'failed') THEN 1 ELSE 0 END")
            ->orderByDesc('id_pembayaran');
    }
}
