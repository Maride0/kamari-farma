<?php

namespace App\Services;

use App\Models\Item;

class MedicalTreatmentRevenueService
{
    // 413 is already reserved for laboratory revenue.
    public const ACCOUNT = '418';

    public const ITEMS = [
        'JSA002' => 'TINDAKAN: NEBULIZER',
        'JSA003' => 'TINDAKAN: RAWAT LUKA',
        'JSA004' => 'TINDAKAN: SUNTIK IM',
    ];

    public function isKnownTreatment(Item $item): bool
    {
        return $item->tipe_item === 'jasa'
            && (self::ITEMS[$item->id_item] ?? null) === $item->nama_item;
    }

    public function accountForNewDetail(Item $item, ?string $sourceAccount): string
    {
        // Old RME sources retain their historical snapshots. A newly billed
        // editable cart can use the corrected, explicitly identified master.
        if ($sourceAccount === '412' && $item->kode_akun_pendapatan === self::ACCOUNT
            && $this->isKnownTreatment($item)) {
            return self::ACCOUNT;
        }

        return $sourceAccount ?: $item->kode_akun_pendapatan;
    }
}
