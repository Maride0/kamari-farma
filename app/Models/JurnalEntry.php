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
    ];

    protected function casts(): array
    {
        return [
            'tgl_jurnal' => 'date',
            'nominal' => 'integer',
        ];
    }

    public function coa(): BelongsTo
    {
        return $this->belongsTo(Coa::class, 'kode_akun', 'kode_akun');
    }
}
