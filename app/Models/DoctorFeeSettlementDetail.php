<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class DoctorFeeSettlementDetail extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['entitlement_amount' => 'integer', 'consultation_gross_snapshot' => 'integer', 'recognition_date' => 'date'];
    }

    protected static function booted(): void
    {
        $immutable = fn () => throw ValidationException::withMessages(['settlement' => 'Rincian pembayaran honor tidak dapat diubah atau dihapus.']);
        static::updating($immutable);
        static::deleting($immutable);
        static::creating(function (self $detail) {
            $settlement = DoctorFeeSettlement::whereKey($detail->settlement_id)->lockForUpdate()->firstOrFail();
            if ($settlement->journalEntries()->exists()) {
                throw ValidationException::withMessages(['settlement' => 'Rincian pembayaran honor yang sudah diposting tidak dapat ditambah.']);
            }
        });
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(DoctorFeeSettlement::class, 'settlement_id');
    }

    public function entitlement(): BelongsTo
    {
        return $this->belongsTo(JurnalEntry::class, 'entitlement_journal_entry_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Pembayaran::class, 'payment_id', 'id_pembayaran');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(TransaksiPenjualan::class, 'transaction_id', 'id_transaksi');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Pasien::class, 'patient_id', 'id_pasien');
    }
}
