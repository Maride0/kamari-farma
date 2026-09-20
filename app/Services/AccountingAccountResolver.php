<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\Setting;
use RuntimeException;

class AccountingAccountResolver
{
    public function cash(): string
    {
        return $this->configured('coa_kas_code', 'coa_kas_bank_code', '111');
    }

    public function bank(): string
    {
        return $this->configured('coa_bank_code', null, '112');
    }

    public function qrisSettlement(): string
    {
        return $this->configured('coa_qris_settlement_code', null, '113');
    }

    public function mdrExpense(): string
    {
        return $this->configured('coa_mdr_qris_code', null, '521');
    }

    public function consultationRevenue(): string
    {
        return $this->configured('coa_pendapatan_jasa_dokter_code', null, '412');
    }

    public function configured(string $key, ?string $legacyKey, string $default): string
    {
        $code = Setting::get($key);
        if (($code === null || $code === '') && $legacyKey) {
            $code = Setting::get($legacyKey);
        }
        $code = (string) ($code ?: $default);

        if (! Coa::whereKey($code)->exists()) {
            throw new RuntimeException("COA '{$code}' untuk setting {$key} tidak ditemukan.");
        }

        return $code;
    }
}
