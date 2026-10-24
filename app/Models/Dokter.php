<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Dokter extends Model
{
    use HasFactory;

    protected $primaryKey = 'id_dokter';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id_dokter',
        'user_id',
        'nomor_str',
        'nomor_izin_praktik',
        'spesialisasi',
        'standard_service_duration_minutes',
        'jadwal_praktek',
        'persentase_fee',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (Dokter $dokter) => $dokter->assertUnreferenced());
        static::updating(function (Dokter $dokter) {
            if ($dokter->isDirty('user_id')) {
                $dokter->assertUnreferenced();
            }
        });
    }

    public function assertUnreferenced(): void
    {
        if ($this->visitRegistrations()->exists() || $this->rmes()->exists() || $this->transaksiPenjualans()->exists()
            || DoctorFeeSettlement::where('doctor_id', $this->id_dokter)->exists()
            || JurnalEntry::whereIn('ref_type', ['doctor_fee', 'doctor_fee_settlement'])
                ->where('assignment', 'doctor_id:'.$this->id_dokter)->exists()) {
            throw ValidationException::withMessages([
                'dokter' => 'Dokter memiliki riwayat klinis atau transaksi dan tidak dapat dihapus atau diganti akunnya. Nonaktifkan akun pengguna dokter melalui menu Pengguna.',
            ]);
        }

        if ($this->practiceSchedules()->exists()) {
            throw ValidationException::withMessages([
                'dokter' => 'Dokter masih memiliki jadwal praktik. Hapus jadwal terlebih dahulu atau nonaktifkan akun dokter.',
            ]);
        }
    }

    public function practiceSchedules(): HasMany
    {
        return $this->hasMany(DoctorPracticeSchedule::class, 'id_dokter', 'id_dokter')
            ->orderBy('weekday')->orderBy('start_time');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function rmes(): HasMany
    {
        return $this->hasMany(Rme::class, 'id_dokter', 'id_dokter');
    }

    public function visitRegistrations(): HasMany
    {
        return $this->hasMany(VisitRegistration::class, 'id_dokter', 'id_dokter');
    }

    public function transaksiPenjualans(): HasMany
    {
        return $this->hasMany(TransaksiPenjualan::class, 'id_dokter', 'id_dokter');
    }
}
