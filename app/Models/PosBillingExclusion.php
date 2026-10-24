<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosBillingExclusion extends Model
{
    public const RME_SERVICE = 'rme_layanan';

    public const PRESCRIPTION_ITEM = 'eresep_item';

    protected $fillable = ['id_transaksi', 'source_type', 'source_id'];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(TransaksiPenjualan::class, 'id_transaksi', 'id_transaksi');
    }
}
