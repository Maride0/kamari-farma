<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosPrescriptionBillingQuantity extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['billed_qty' => 'integer', 'stock_factor_snapshot' => 'integer', 'harga_satuan' => 'integer'];
    }
}
