<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            'apotek_name' => 'Apotek Kamari Farma',
            'apotek_address' => 'Jl. Musyawarah No. 49A RT/RW. 004/004 Kel. Sawah, Kec. Ciputat, Kota Tangerang Selatan',
            'apotek_phone' => '08111406662',
            'apotek_sia' => '140422001411140003',
            'apotek_operational_hours' => 'Setiap Hari: 07.30-21.30 WIB',
            'apoteker_penanggung_jawab_name' => 'apt. Septa Rahmadini, S. Farm',
            'apoteker_sipa' => '446.08/125-DPMPTSP/OL/2024',
            'apoteker_stra' => 'CL00001008980586',
            'vat_percent' => '11',
            'price_tax_mode' => 'exclusive',
            'doctor_fee_percent' => '60',
            'qris_mdr_percent' => '0.007',
            'coa_kas_code' => '111',
            'coa_bank_code' => '112',
            'coa_qris_settlement_code' => '113',
            'coa_mdr_qris_code' => '521',
            'coa_kas_bank_code' => '111',
            'coa_penjualan_obat_code' => '411',
            'coa_ppn_keluaran_code' => '213',
            'coa_pendapatan_jasa_dokter_code' => '412',
            'coa_utang_jasa_dokter_code' => '212',
        ];

        foreach ($defaults as $key => $value) {
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => $value]
            );
        }
    }
}
