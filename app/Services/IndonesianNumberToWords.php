<?php

namespace App\Services;

class IndonesianNumberToWords
{
    private const WORDS = [
        'NOL', 'SATU', 'DUA', 'TIGA', 'EMPAT', 'LIMA', 'ENAM', 'TUJUH', 'DELAPAN', 'SEMBILAN',
        'SEPULUH', 'SEBELAS',
    ];

    public static function rupiah(int $amount): string
    {
        $amount = max(0, $amount);

        return self::convert($amount).' RUPIAH';
    }

    private static function convert(int $number): string
    {
        if ($number < 12) {
            return self::WORDS[$number];
        }

        if ($number < 20) {
            return self::convert($number - 10).' BELAS';
        }

        if ($number < 100) {
            return self::convert(intdiv($number, 10)).' PULUH'.($number % 10 ? ' '.self::convert($number % 10) : '');
        }

        if ($number < 200) {
            return 'SERATUS'.($number - 100 ? ' '.self::convert($number - 100) : '');
        }

        if ($number < 1000) {
            return self::convert(intdiv($number, 100)).' RATUS'.($number % 100 ? ' '.self::convert($number % 100) : '');
        }

        if ($number < 2000) {
            return 'SERIBU'.($number - 1000 ? ' '.self::convert($number - 1000) : '');
        }

        if ($number < 1_000_000) {
            return self::convert(intdiv($number, 1000)).' RIBU'.($number % 1000 ? ' '.self::convert($number % 1000) : '');
        }

        if ($number < 1_000_000_000) {
            return self::convert(intdiv($number, 1_000_000)).' JUTA'.($number % 1_000_000 ? ' '.self::convert($number % 1_000_000) : '');
        }

        if ($number < 1_000_000_000_000) {
            return self::convert(intdiv($number, 1_000_000_000)).' MILIAR'.($number % 1_000_000_000 ? ' '.self::convert($number % 1_000_000_000) : '');
        }

        return self::convert(intdiv($number, 1_000_000_000_000)).' TRILIUN'.($number % 1_000_000_000_000 ? ' '.self::convert($number % 1_000_000_000_000) : '');
    }
}
