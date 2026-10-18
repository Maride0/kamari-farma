<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class DoctorFeeSettlement extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_year' => 'integer', 'period_month' => 'integer', 'total_amount' => 'integer',
            'paid_at' => \App\Casts\ApplicationDateTime::class];
    }

    protected static function booted(): void
    {
        $immutable = fn () => throw ValidationException::withMessages(['settlement' => 'Pembayaran honor yang sudah dicatat tidak dapat diubah atau dihapus.']);
        static::updating($immutable);
        static::deleting($immutable);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Dokter::class, 'doctor_id', 'id_dokter');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(Coa::class, 'payment_account_code', 'kode_akun');
    }

    public function details(): HasMany
    {
        return $this->hasMany(DoctorFeeSettlementDetail::class, 'settlement_id')->orderBy('id');
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JurnalEntry::class, 'doctor_fee_settlement_id');
    }
}
