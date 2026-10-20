<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Pasien;

class PasienSeeder extends Seeder
{
    public function run(): void
    {
        // Fixed current demo identities: reseeding must not regenerate NIKs or lose allergies.
        $seedPatients = [
            [
                'id_pasien' => 'PSN001',
                'nik' => '3273016108045934',
                'alergi' => null,
                'no_rm' => 'RM001',
                'nama_pasien' => 'Maryam Fatimah Ahyuddin',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2004-08-21',
                'no_telp' => '081213535975',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN002',
                'nik' => '3273015709050421',
                'alergi' => null,
                'no_rm' => 'RM002',
                'nama_pasien' => 'Siti Fara Ryska',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-09-17',
                'no_telp' => '081213456789',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN003',
                'nik' => '3273015305053316',
                'alergi' => null,
                'no_rm' => 'RM003',
                'nama_pasien' => 'Salma Arifah',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-05-13',
                'no_telp' => '08123423123',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN004',
                'nik' => '3273011403027782',
                'alergi' => null,
                'no_rm' => 'RM004',
                'nama_pasien' => 'Jason',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '2002-03-14',
                'no_telp' => '082143156863',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN005',
                'nik' => '3273015709057431',
                'alergi' => 'Amoxicillin — gatal dan ruam',
                'no_rm' => 'RM005',
                'nama_pasien' => 'Neva Talitha Amodia',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-09-17',
                'no_telp' => '082172433157',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN006',
                'nik' => '3273015305056924',
                'alergi' => null,
                'no_rm' => 'RM006',
                'nama_pasien' => 'Vanesha Aulia Anggraeni',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-05-13',
                'no_telp' => '081321127021',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN007',
                'nik' => '3273015111055299',
                'alergi' => null,
                'no_rm' => 'RM007',
                'nama_pasien' => 'Chepi Luna Sereniti',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-11-11',
                'no_telp' => '089506228904',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN008',
                'nik' => '3273015407053617',
                'alergi' => null,
                'no_rm' => 'RM008',
                'nama_pasien' => 'Tyara Yulian Putri',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-07-14',
                'no_telp' => '089628858002',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN009',
                'nik' => '3273014805058883',
                'alergi' => null,
                'no_rm' => 'RM009',
                'nama_pasien' => 'Syakira Naura Amalia',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-05-08',
                'no_telp' => '089505694436',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN010',
                'nik' => '3273011403924479',
                'alergi' => 'amoxilin',
                'no_rm' => 'RM010',
                'nama_pasien' => 'Brando Franco Windah',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '1992-03-14',
                'no_telp' => '08988066222',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN011',
                'nik' => '3273010307040436',
                'alergi' => null,
                'no_rm' => 'RM011',
                'nama_pasien' => 'Farrel Dharmawan',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '2004-07-03',
                'no_telp' => '087787522590',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN012',
                'nik' => '3273010812050361',
                'alergi' => null,
                'no_rm' => 'RM012',
                'nama_pasien' => 'Suara Jingga',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '2005-12-08',
                'no_telp' => '082127894461',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN013',
                'nik' => '3273010910029609',
                'alergi' => null,
                'no_rm' => 'RM013',
                'nama_pasien' => 'Jaudan Afzal',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '2002-10-09',
                'no_telp' => '081295220076',
                'alamat' => 'Bandung',
            ],
        ];

        foreach ($seedPatients as $p) {
            $payload = [
                'nama_pasien' => $p['nama_pasien'],
                'nik' => $p['nik'],
                'alergi' => $p['alergi'],
                'no_rm' => $p['no_rm'],
                'tgl_lahir' => $p['tgl_lahir'],
                'jenis_kelamin' => $p['jenis_kelamin'],
                'alamat' => $p['alamat'],
                'no_telp' => $p['no_telp'],
            ];

            Pasien::updateOrCreate(
                ['id_pasien' => $p['id_pasien']],
                $payload
            );
        }
    }
}
