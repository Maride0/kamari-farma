<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Pasien;

class PasienSeeder extends Seeder
{
    public function run(): void
    {
        $seedPatients = [
            [
                'id_pasien' => 'PSN001',
                'no_rm' => 'RM001',
                'nama_pasien' => 'Maryam Fatimah Ahyuddin',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2004-08-21',
                'no_telp' => '081213535975',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN002',
                'no_rm' => 'RM002',
                'nama_pasien' => 'Siti Fara Ryska',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-09-17',
                'no_telp' => '081213456789',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN003',
                'no_rm' => 'RM003',
                'nama_pasien' => 'Salma Arifah',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-05-13',
                'no_telp' => '08123423123',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN004',
                'no_rm' => 'RM004',
                'nama_pasien' => 'Jason',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '2002-03-14',
                'no_telp' => '082143156863',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN005',
                'no_rm' => 'RM005',
                'nama_pasien' => 'Neva Talitha Amodia',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-09-17',
                'no_telp' => '082172433157',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN006',
                'no_rm' => 'RM006',
                'nama_pasien' => 'Vanesha Aulia Anggraeni',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-05-13',
                'no_telp' => '081321127021',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN007',
                'no_rm' => 'RM007',
                'nama_pasien' => 'Chepi Luna Sereniti',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-11-11',
                'no_telp' => '089506228904',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN008',
                'no_rm' => 'RM008',
                'nama_pasien' => 'Tyara Yulian Putri',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-07-14',
                'no_telp' => '089628858002',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN009',
                'no_rm' => 'RM009',
                'nama_pasien' => 'Syakira Naura Amalia',
                'jenis_kelamin' => 'P',
                'tgl_lahir' => '2005-05-08',
                'no_telp' => '089505694436',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN010',
                'no_rm' => 'RM010',
                'nama_pasien' => 'Brando Franco Windah',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '1992-03-14',
                'no_telp' => '08988066222',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN011',
                'no_rm' => 'RM011',
                'nama_pasien' => 'Farrel Dharmawan',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '2004-07-03',
                'no_telp' => '087787522590',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN012',
                'no_rm' => 'RM012',
                'nama_pasien' => 'Suara Jingga',
                'jenis_kelamin' => 'L',
                'tgl_lahir' => '2005-12-08',
                'no_telp' => '082127894461',
                'alamat' => 'Bandung',
            ],
            [
                'id_pasien' => 'PSN013',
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
                'nik' => $this->generateFakeNikFromBirthdate($p['tgl_lahir'], $p['jenis_kelamin'] === 'P'),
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

    /**
     * Generate NIK format-valid (dummy) from birthdate + gender.
     * NOTE: Ini bukan NIK asli/terdaftar Dukcapil, hanya format-valid untuk data demo.
     */
    private function generateFakeNikFromBirthdate(string $birthdate, bool $female = false): string
    {
        // kode wilayah dummy (Bandung)
        $prov = '32';
        $kab  = '73';
        $kec  = '01';

        // birthdate: YYYY-MM-DD
        [$y, $m, $d] = explode('-', $birthdate);

        $day = (int) $d;
        if ($female) {
            $day += 40; // rule umum NIK: perempuan +40 di tanggal
        }

        $dd = str_pad((string) $day, 2, '0', STR_PAD_LEFT);
        $mm = str_pad((string) ((int) $m), 2, '0', STR_PAD_LEFT);
        $yy = substr($y, -2);

        $tgl = $dd . $mm . $yy;

        // 4 digit urut acak
        $urut = str_pad((string) rand(1, 9999), 4, '0', STR_PAD_LEFT);

        return $prov . $kab . $kec . $tgl . $urut;
    }
}
