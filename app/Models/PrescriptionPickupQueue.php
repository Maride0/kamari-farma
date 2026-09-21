<?php

namespace App\Models;

use App\Casts\ApplicationDateTime;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrescriptionPickupQueue extends Model
{
    use HasFactory;

    public const STATUS_WAITING = 'waiting';
    public const STATUS_PREPARING = 'preparing';
    public const STATUS_READY = 'ready';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_WAITING,
        self::STATUS_PREPARING,
        self::STATUS_READY,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    protected $table = 'prescription_pickup_queues';
    protected $primaryKey = 'id_queue';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_queue',
        'id_transaksi',
        'id_eresep',
        'queue_date',
        'queue_number',
        'queued_at',
        'status',
        'preparing_at',
        'ready_at',
        'completed_at',
        'cancelled_at',
        'preparing_by',
        'completed_by',
    ];

    protected function casts(): array
    {
        return [
            'queue_date' => 'date',
            'queued_at' => ApplicationDateTime::class,
            'preparing_at' => ApplicationDateTime::class,
            'ready_at' => ApplicationDateTime::class,
            'completed_at' => ApplicationDateTime::class,
            'cancelled_at' => ApplicationDateTime::class,
            'queue_number' => 'integer',
        ];
    }

    public function transaksi(): BelongsTo
    {
        return $this->belongsTo(TransaksiPenjualan::class, 'id_transaksi', 'id_transaksi');
    }

    public function eResep(): BelongsTo
    {
        return $this->belongsTo(EResep::class, 'id_eresep', 'id_eresep');
    }

    public function preparingBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'preparing_by');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public static function statuses(): array
    {
        return self::STATUSES;
    }
}
