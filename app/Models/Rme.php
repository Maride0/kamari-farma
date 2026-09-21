<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class Rme extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_CLAIMED = 'claimed';
    public const STATUS_FINAL = 'final';

    protected $primaryKey = 'id_rme';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id_rme',
        'id_pasien',
        'id_dokter',
        'tgl_kunjungan',
        'keluhan',
        'pemeriksaan',
        'tekanan_darah',
        'nadi',
        'suhu',
        'rr',
        'spo2',
        'berat_badan',
        'tinggi_badan',
        'lingkar_kepala',
        'lingkar_perut',
        'lokasi_nyeri',
        'skala_nyeri',
        'assessment',
        'diagnosis',
        'icd10_code_id',
        'diagnosis_text',
        'tindakan',
        'status_rme',
    ];

    protected static function booted(): void
    {
        static::updating(function (Rme $rme) {
            if ($rme->isDirty('registered_at') || ($rme->getOriginal('registered_at') !== null && $rme->isDirty('tgl_kunjungan'))) {
                throw ValidationException::withMessages(['registered_at' => 'Waktu pendaftaran tidak dapat diubah.']);
            }
            if ($rme->getOriginal('id_dokter') !== null && $rme->isDirty('id_dokter')) {
                throw ValidationException::withMessages([
                    'id_dokter' => 'Dokter kunjungan tidak dapat diganti. Batalkan kunjungan draft dan daftarkan ulang dengan dokter yang benar.',
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'tgl_kunjungan' => 'date',
            'registered_at' => \App\Casts\ApplicationDateTime::class,
            'skala_nyeri' => 'integer',
            'lingkar_kepala' => 'decimal:2',
            'lingkar_perut' => 'decimal:2',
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

    public function icd10Code(): BelongsTo
    {
        return $this->belongsTo(Icd10Code::class, 'icd10_code_id', 'id');
    }

    public function eResep(): HasOne
    {
        return $this->hasOne(EResep::class, 'id_rme', 'id_rme');
    }

    public function layanan(): HasMany
    {
        return $this->hasMany(RmeLayanan::class, 'id_rme', 'id_rme');
    }

    public function transaksiPenjualans(): HasMany
    {
        return $this->hasMany(TransaksiPenjualan::class, 'id_rme', 'id_rme');
    }

    public function visitRegistration(): HasOne
    {
        return $this->hasOne(VisitRegistration::class, 'id_rme', 'id_rme');
    }
}
