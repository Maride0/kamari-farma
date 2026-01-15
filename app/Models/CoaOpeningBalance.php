<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoaOpeningBalance extends Model
{
    protected $table = 'coa_opening_balances';

    protected $fillable = [
        'kode_akun',
        'as_of_date',
        'amount',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'as_of_date' => 'date',
    ];

    public function coa(): BelongsTo
    {
        return $this->belongsTo(Coa::class, 'kode_akun', 'kode_akun');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
