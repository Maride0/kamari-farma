<?php

namespace Tests\Concerns;

use App\Models\TransaksiPenjualan;
use App\Services\TransactionTotalService;

trait ProvidesCashTender
{
    /** Existing payment regressions explicitly tender the complete fixture total. */
    private function cashTenderFor(string $transactionId): int
    {
        return app(TransactionTotalService::class)->calculate(TransaksiPenjualan::findOrFail($transactionId))['total'];
    }
}
