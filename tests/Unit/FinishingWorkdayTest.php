<?php

namespace Tests\Unit;

use App\Support\FinishingWorkday;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FinishingWorkdayTest extends TestCase
{
    #[DataProvider('examples')]
    public function testFinishingOperationsUseNineHourWeekdays(string $end, float $days, string $ready): void
    {
        $this->assertSame($ready . '+05:00', FinishingWorkday::finishAt($end . '+05:00', $days));
    }

    public static function examples(): array
    {
        return [
            'full day' => ['2026-11-09T08:00:00', 1, '2026-11-09T17:00:00'],
            'half day' => ['2026-11-09T08:00:00', 0.5, '2026-11-09T12:30:00'],
            'before work' => ['2026-11-09T06:00:00', 1, '2026-11-09T17:00:00'],
            'sewing ends at night' => ['2026-11-09T20:00:00', 1, '2026-11-10T17:00:00'],
            'saturday' => ['2026-11-07T12:00:00', 1, '2026-11-09T17:00:00'],
            'sunday' => ['2026-11-08T12:00:00', 1, '2026-11-09T17:00:00'],
            'friday remainder' => ['2026-11-06T15:00:00', 1, '2026-11-09T15:00:00'],
            'shift boundary' => ['2026-11-06T17:00:00', 1, '2026-11-09T17:00:00'],
            'multiple days' => ['2026-11-06T08:00:00', 1.5, '2026-11-09T12:30:00'],
            'zero time' => ['2026-11-07T20:00:00', 0, '2026-11-07T20:00:00']
        ];
    }
}
