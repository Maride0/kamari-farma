<?php

namespace App\Services;

/** Pure historical presentation: no relationships, master lookups, or writes. */
class TransactionComponentPresenter
{
    private const ORDER = [
        'Konsultasi Dokter', 'Tindakan Medis', 'Laboratorium', 'Obat Siap Pakai',
        'Obat Racikan', 'Bahan/Alat Medis', 'Bahan Kemasan', 'Jasa Racik',
        'Jasa Lainnya', 'Obat', 'Komponen belum terklasifikasi',
    ];

    public function labels(iterable $details): array
    {
        $found = [];
        foreach ($details as $detail) {
            $found[$this->component($detail)] = true;
        }
        if ($found === []) {
            $found['Komponen belum terklasifikasi'] = true;
        }

        return array_values(array_filter(self::ORDER, fn ($label) => isset($found[$label])));
    }

    public function describe(iterable $details): string
    {
        return implode(' · ', $this->labels($details));
    }

    private function component(mixed $detail): string
    {
        $unknown = 'Komponen belum terklasifikasi';
        $account = (string) data_get($detail, 'kode_akun_pendapatan', '');
        $type = (string) data_get($detail, 'item_type_snapshot', '');
        $marker = (string) data_get($detail, 'racikan_component_type', '');
        $ordinary = filled(data_get($detail, 'eresep_item_id'));
        $ingredient = filled(data_get($detail, 'e_resep_racikan_ingredient_id'));
        $group = filled(data_get($detail, 'e_resep_racikan_id'));
        $service = filled(data_get($detail, 'rme_layanan_id'));
        $material = filled(data_get($detail, 'rme_layanan_material_id'));
        $id = (string) data_get($detail, 'id_item', '');
        $name = mb_strtoupper(trim((string) data_get($detail, 'nama_item_snapshot', '')));

        // Conflicting provenance wins over a convenient account/name inference.
        if (($ordinary && ($ingredient || $group || $marker !== '' || $service || $material))
            || ($service && ($ingredient || $group || $marker !== '' || $material))
            || ($ingredient && $marker !== '' && $marker !== 'ingredient')
            || ($marker !== '' && ! in_array($marker, ['ingredient', 'fee', 'packaging'], true))) {
            return $unknown;
        }
        $expectedTypes = ['411' => 'obat', '412' => 'jasa', '413' => 'jasa', '418' => 'jasa',
            '415' => 'jasa', '416' => 'lainnya', '417' => 'lainnya'];
        if ($type !== '' && isset($expectedTypes[$account]) && $type !== $expectedTypes[$account]) {
            return $unknown;
        }
        // Stable seeded identities are checked against historical names, never current Items.
        $known = ['JSA001' => 'KONSULTASI DOKTER'] + MedicalTreatmentRevenueService::ITEMS + LaboratoryRevenueService::ITEMS;
        $serviceAccounts = static fn ($key) => $key === 'JSA001' ? ['412']
            : (isset(MedicalTreatmentRevenueService::ITEMS[$key]) ? ['412', '418'] : ['412', '413']);
        $allowed = $serviceAccounts($id);
        if (isset($known[$id]) && ((! in_array($account, $allowed, true)) || ($name !== '' && $name !== $known[$id]))) {
            return $unknown;
        }
        $namedService = array_search($name, $known, true);
        if ($namedService !== false && ! in_array($account, $serviceAccounts($namedService), true)) {
            return $unknown;
        }
        if ($marker === 'ingredient' || $ingredient) {
            return $account === '411' && ! $material ? 'Obat Racikan' : $unknown;
        }
        if ($marker === 'fee') {
            return $account === '415' && ! $material ? 'Jasa Racik' : $unknown;
        }
        if ($marker === 'packaging') {
            return $account === '416' ? 'Bahan Kemasan' : $unknown;
        }
        if ($group) {
            return match ($account) {
                '411' => ! $material ? 'Obat Racikan' : $unknown,
                '415' => ! $material ? 'Jasa Racik' : $unknown,
                '416' => 'Bahan Kemasan', default => $unknown,
            };
        }
        if (($ordinary && $account !== '411') || ($material && $account !== '417')
            || ($service && ! in_array($account, ['412', '413', '418', '415'], true))) {
            return $unknown;
        }

        if ($id === 'JSA001' && $name === $known[$id]) {
            return $account === '412' ? 'Konsultasi Dokter' : $unknown;
        }
        if (isset(MedicalTreatmentRevenueService::ITEMS[$id]) && $name === MedicalTreatmentRevenueService::ITEMS[$id]) {
            return in_array($account, ['412', '418'], true) ? 'Tindakan Medis' : $unknown;
        }
        if (isset(LaboratoryRevenueService::ITEMS[$id]) && $name === LaboratoryRevenueService::ITEMS[$id]) {
            return in_array($account, ['412', '413'], true) ? 'Laboratorium' : $unknown;
        }

        return match ($account) {
            '411' => $ordinary ? 'Obat Siap Pakai' : 'Obat',
            '412' => 'Jasa Lainnya', '413' => 'Laboratorium', '418' => 'Tindakan Medis',
            '415' => 'Jasa Racik', '416' => 'Bahan Kemasan', '417' => 'Bahan/Alat Medis',
            default => $type === 'obat' ? 'Obat' : ($type === 'jasa' ? 'Jasa Lainnya' : $unknown),
        };
    }
}
