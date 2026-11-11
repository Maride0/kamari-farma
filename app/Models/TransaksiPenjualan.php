<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;

class TransaksiPenjualan extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_transaksi';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id_transaksi',
        'no_transaksi',
        'id_pasien',
        'id_dokter',
        'id_kasir',
        'id_rme',
        'id_eresep',
        'tgl_transaksi',
        'subtotal',
        'diskon',
        'total',
        'status_pembayaran',
        'display_token',
        'racikan_pos_resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'tgl_transaksi' => 'date',
            'subtotal' => 'integer',
            'diskon' => 'integer',
            'total' => 'integer',
            'finalized_at' => 'datetime',
            'racikan_pos_resolved_at' => 'datetime',
        ];
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class, 'id_pasien', 'id_pasien');
    }

    public function dokter(): BelongsTo
    {
        return $this->belongsTo(Dokter::class, 'id_dokter', 'id_dokter');
    }

    public function kasir(): BelongsTo
    {
        return $this->belongsTo(Kasir::class, 'id_kasir', 'id_kasir');
    }

    public function rme(): BelongsTo
    {
        return $this->belongsTo(Rme::class, 'id_rme', 'id_rme');
    }

    public function eResep(): BelongsTo
    {
        return $this->belongsTo(EResep::class, 'id_eresep', 'id_eresep');
    }

    public function detailTransaksis(): HasMany
    {
        return $this->hasMany(DetailTransaksi::class, 'id_transaksi', 'id_transaksi');
    }

    public function pembayarans(): HasMany
    {
        return $this->hasMany(Pembayaran::class, 'id_transaksi', 'id_transaksi');
    }

    public function racikanPosGroups(): HasMany
    {
        return $this->hasMany(RacikanPosGroup::class, 'id_transaksi', 'id_transaksi');
    }

    public function billingExclusions(): HasMany
    {
        return $this->hasMany(PosBillingExclusion::class, 'id_transaksi', 'id_transaksi');
    }

    public function prescriptionBillingQuantities(): HasMany
    {
        return $this->hasMany(PosPrescriptionBillingQuantity::class, 'id_transaksi', 'id_transaksi');
    }

    public function pharmacyQueue(): HasOne
    {
        return $this->hasOne(PrescriptionPickupQueue::class, 'id_transaksi', 'id_transaksi');
    }

    public static function invoiceColumn(): ?string
    {
        static $column = null;

        if ($column !== null) {
            return $column !== '' ? $column : null;
        }

        foreach (['no_invoice', 'invoice_no', 'nomor_invoice', 'invoice_number'] as $candidate) {
            if (Schema::hasColumn('transaksi_penjualans', $candidate)) {
                $column = $candidate;

                return $column;
            }
        }

        $column = '';

        return null;
    }

    public function invoiceNumber(): ?string
    {
        $column = self::invoiceColumn();

        return $column ? ($this->{$column} ?? null) : null;
    }
}
