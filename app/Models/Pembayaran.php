<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pembayaran extends Model
{
    use HasFactory;

    public const QRIS_IN_PROGRESS = ['unpaid', 'pending', 'created', 'authorize'];
    public const QRIS_TERMINAL = ['expired', 'failed'];
    public const QRIS_PAID = ['paid_by_customer', 'settled_to_bank'];

    /** Conservative read compatibility: any recorded success blocks a second charge. */
    public const SUCCESSFUL_STATUSES = ['settlement', 'paid', 'capture', 'paid_by_customer', 'settled_to_bank', 'settled'];

    public function scopeSuccessful(Builder $query): Builder
    {
        return $query->whereIn('status_pembayaran', self::SUCCESSFUL_STATUSES);
    }

    public function isSuccessful(): bool
    {
        return in_array(self::normalizeQrisStatus($this->status_pembayaran), self::QRIS_PAID, true);
    }

    /** Read compatibility only; persistence keeps the existing canonical enum. */
    public static function normalizeQrisStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'expire' => 'expired',
            'cancel', 'cancelled', 'deny', 'denied', 'failure' => 'failed',
            'settlement', 'capture', 'paid', 'settled' => 'paid_by_customer',
            default => strtolower(trim((string) $status)),
        };
    }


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
