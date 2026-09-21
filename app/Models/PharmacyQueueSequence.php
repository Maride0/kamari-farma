<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PharmacyQueueSequence extends Model
{
    protected $table = 'pharmacy_queue_sequences';
    protected $primaryKey = 'queue_date';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['queue_date', 'next_number'];

    protected function casts(): array
    {
        return [
            'queue_date' => 'date',
            'next_number' => 'integer',
        ];
    }
}
