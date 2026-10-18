<?php

namespace App\Services;

use App\Models\Item;

class LaboratoryRevenueService
{
    public const ACCOUNT = '413';

    public const ITEMS = [
        'JSA005' => 'LAB: CEK GULA DARAH',
        'JSA006' => 'LAB: CEK KOLESTEROL',
        'JSA007' => 'LAB: CEK ASAM URAT',
    ];

    public function isKnownLaboratory(Item $item): bool
    {
        return $item->tipe_item === 'jasa'
            && (self::ITEMS[$item->id_item] ?? null) === $item->nama_item;
    }

    /** Only new/editable POS details are corrected; the clinical source stays intact. */
    public function accountForNewDetail(Item $item, ?string $sourceAccount): string
    {
        if ($sourceAccount === '412' && $item->kode_akun_pendapatan === self::ACCOUNT
            && $this->isKnownLaboratory($item)) {
            return self::ACCOUNT;
        }

        return $sourceAccount ?: $item->kode_akun_pendapatan;
    }
}
