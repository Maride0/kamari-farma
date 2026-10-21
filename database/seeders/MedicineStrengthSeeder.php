<?php

namespace Database\Seeders;

use App\Models\Item;
use App\Services\MedicineStrengthService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MedicineStrengthSeeder extends Seeder
{
    // Reviewed dummy/demo product identities. No name/packaging inference.
    public const DEMO = [
        'OBT039' => ['PARACETAMOL 500 MG TABLET', '500', 'TABLET'],
        'OBT030' => ['CEFADROXIL HEXPHARM JAYA 500 MG KAPSUL', '500', 'KAPSUL'],
        'OBT036' => ['DEXAMETHASONE HARSEN 0.75 MG KAPLET', '0.75', 'KAPLET'],
        'OBT019' => ['ALLOPURINOL HEXPHARM 100 MG STRIP 10 TABLET', '100', 'TABLET'],
        'OBT025' => ['AMOXICILLIN HEXPHARM 500 MG STRIP 10 KAPLET', '500', 'KAPLET'],
        'OBT017' => ['AMBROXOL HCL TRIMAN 30 MG STRIP 10 TABLET', '30', 'TABLET'],
        'OBT018' => ['DOMPERIDONE HEXPHARM 10 MG TABLET', '10', 'TABLET'],
        'OBT020' => ['AMLODIPINE HEXPHARM 5 MG STRIP 10 TABLET', '5', 'TABLET'],
        'OBT026' => ['CIPROFLOXACIN HEXPHARM 500 MG STRIP', '500', 'TABLET'],
        'OBT029' => ['GABAPENTIN OGB DEXA MEDICA 300 MG STRIP 10', '300', 'KAPSUL'],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $service = app(MedicineStrengthService::class);
            $items = Item::whereIn('id_item', array_keys(self::DEMO))->orderBy('id_item')->lockForUpdate()->get()->keyBy('id_item');
            // Validate every target before any metadata is written.
            foreach (self::DEMO as $id => [$name, $value, $denominator]) {
                $item = $items->get($id);
                if (! $item || $item->nama_item !== $name || $service->baseCode($item) !== $denominator) {
                    throw new RuntimeException("Kekuatan demo {$id}: identitas atau satuan dasar tidak sesuai master yang disetujui.");
                }
                $proposed = clone $item;
                $proposed->fill(['strength_value' => $value, 'strength_unit' => 'MG', 'strength_denominator_unit' => $denominator, 'dose_calculation_enabled' => true]);
                $service->validate($proposed);
            }
            foreach (self::DEMO as $id => [$name, $value, $denominator]) {
                $item = $items[$id];
                $item->fill(['strength_value' => $value, 'strength_unit' => 'MG', 'strength_denominator_unit' => $denominator, 'dose_calculation_enabled' => true]);
                if ($item->isDirty()) $item->save();
            }
        });
    }
}
