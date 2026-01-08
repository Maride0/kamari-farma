<?php

namespace Database\Seeders;

use App\Models\Icd10Code;
use Illuminate\Database\Seeder;

class Icd10CodeSeeder extends Seeder
{
    public function run(): void
    {
        $codes = [
            ['code' => 'J00', 'name' => 'Acute nasopharyngitis (common cold)'],
            ['code' => 'J02.9', 'name' => 'Acute pharyngitis, unspecified'],
            ['code' => 'J03.9', 'name' => 'Acute tonsillitis, unspecified'],
            ['code' => 'J06.9', 'name' => 'Acute upper respiratory infection, unspecified'],
            ['code' => 'R05', 'name' => 'Cough'],
            ['code' => 'R50.9', 'name' => 'Fever, unspecified'],
            ['code' => 'R07.0', 'name' => 'Pain in throat'],
            ['code' => 'R09.81', 'name' => 'Nasal congestion'],
            ['code' => 'R10.9', 'name' => 'Unspecified abdominal pain'],
            ['code' => 'A09', 'name' => 'Infectious gastroenteritis and colitis, unspecified'],
            ['code' => 'K29.7', 'name' => 'Gastritis, unspecified'],
            ['code' => 'K21.9', 'name' => 'Gastro-esophageal reflux disease without esophagitis'],
            ['code' => 'K30', 'name' => 'Functional dyspepsia'],
            ['code' => 'R11', 'name' => 'Nausea and vomiting'],
            ['code' => 'R19.7', 'name' => 'Diarrhea, unspecified'],
            ['code' => 'E11.9', 'name' => 'Type 2 diabetes mellitus without complications'],
            ['code' => 'I10', 'name' => 'Essential (primary) hypertension'],
            ['code' => 'E78.5', 'name' => 'Hyperlipidemia, unspecified'],
            ['code' => 'E66.9', 'name' => 'Obesity, unspecified'],
            ['code' => 'M54.5', 'name' => 'Low back pain'],
            ['code' => 'M54.2', 'name' => 'Cervicalgia'],
            ['code' => 'M79.1', 'name' => 'Myalgia'],
            ['code' => 'M25.5', 'name' => 'Pain in joint'],
            ['code' => 'R51', 'name' => 'Headache'],
            ['code' => 'G43.9', 'name' => 'Migraine, unspecified'],
            ['code' => 'H10.9', 'name' => 'Conjunctivitis, unspecified'],
            ['code' => 'H66.9', 'name' => 'Otitis media, unspecified'],
            ['code' => 'J30.9', 'name' => 'Allergic rhinitis, unspecified'],
            ['code' => 'L20.9', 'name' => 'Atopic dermatitis, unspecified'],
            ['code' => 'L30.9', 'name' => 'Dermatitis, unspecified'],
            ['code' => 'L50.9', 'name' => 'Urticaria, unspecified'],
            ['code' => 'B00.9', 'name' => 'Herpesviral infection, unspecified'],
            ['code' => 'B01.9', 'name' => 'Varicella without complication'],
            ['code' => 'B02.9', 'name' => 'Zoster without complications'],
            ['code' => 'B34.9', 'name' => 'Viral infection, unspecified'],
            ['code' => 'N39.0', 'name' => 'Urinary tract infection, site not specified'],
            ['code' => 'N76.0', 'name' => 'Acute vaginitis'],
            ['code' => 'N94.6', 'name' => 'Dysmenorrhea, unspecified'],
            ['code' => 'R07.9', 'name' => 'Chest pain, unspecified'],
            ['code' => 'R06.02', 'name' => 'Shortness of breath'],
            ['code' => 'R42', 'name' => 'Dizziness and giddiness'],
            ['code' => 'F41.9', 'name' => 'Anxiety disorder, unspecified'],
            ['code' => 'F32.9', 'name' => 'Major depressive disorder, single episode, unspecified'],
            ['code' => 'G47.0', 'name' => 'Insomnia'],
            ['code' => 'K52.9', 'name' => 'Noninfective gastroenteritis and colitis, unspecified'],
            ['code' => 'J45.909', 'name' => 'Unspecified asthma, uncomplicated'],
            ['code' => 'R60.0', 'name' => 'Localized edema'],
            ['code' => 'R21', 'name' => 'Rash and other nonspecific skin eruption'],
            ['code' => 'Z00.0', 'name' => 'General adult medical examination'],
            ['code' => 'Z00.1', 'name' => 'Routine child health examination'],
        ];

        foreach ($codes as $entry) {
            Icd10Code::firstOrCreate(
                ['code' => $entry['code']],
                ['name' => $entry['name']]
            );
        }
    }
}
