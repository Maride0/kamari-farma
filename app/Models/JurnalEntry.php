<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JurnalEntry extends Model
{
    use HasFactory;

    protected $table = 'jurnal_entries';

    protected $fillable = [
        'tgl_jurnal',
        'ref_type',
        'ref_id',
        'keterangan',
        'kode_akun',
        'posisi_dr_cr',
        'nominal',
        'assignment',
        'doctor_fee_settlement_id',
    ];

    protected function casts(): array
    {
        return [
            'tgl_jurnal' => 'date',
            'nominal' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $protect = function (JurnalEntry $entry) {
            if ($entry->doctor_fee_settlement_id !== null || $entry->getOriginal('doctor_fee_settlement_id') !== null
                || DoctorFeeSettlementDetail::where('entitlement_journal_entry_id', $entry->id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'settlement' => 'Jurnal pembayaran honor dan hak honor yang sudah dibayar tidak dapat diubah atau dihapus.',
                ]);
            }
        };
        static::updating($protect);
        static::deleting($protect);
    }

    public function doctorFeeSettlement(): BelongsTo
    {
        return $this->belongsTo(DoctorFeeSettlement::class, 'doctor_fee_settlement_id');
    }

    public function coa(): BelongsTo
    {
        return $this->belongsTo(Coa::class, 'kode_akun', 'kode_akun');
    }
}
