<?php

namespace Tests\Unit;

use App\View\PrescriptionDose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PrescriptionDoseTest extends TestCase
{
    #[DataProvider('doses')]
    public function test_snapshot_only_presentation(?string $dose, ?string $unit, string $expected): void
    {
        $this->assertSame($expected, PrescriptionDose::format($dose, $unit));
    }

    public static function doses(): array
    {
        return [
            ['5 MG', 'TABLET', '5 mg/tablet'],
            ['500 mg', 'kapsul', '500 mg/kapsul'],
            ['0.75 mg', 'kaplet', '0.75 mg/kaplet'],
            [null, 'tablet', '-'],
            [' ', 'tablet', '-'],
            ['5 mg', null, '5 mg'],
            ['5 mg', 'strip', '5 mg'],
            ['5 mg', 'mg', '5 mg'],
            ['5 mg/tablet', 'tablet', '5 mg/tablet'],
            ['3 kali sehari', 'tablet', '3 kali sehari'],
            ['Legacy dose', 'tablet', 'Legacy dose'],
        ];
    }
}
