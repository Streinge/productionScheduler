<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class FinishingWorkday
{
    // Девять часов с учётом обеда: 08:00–17:00, только понедельник–пятница.
    public static function finishAt(string $sewingEndAt, float $days): string
    {
        $moment = CarbonImmutable::parse($sewingEndAt);
        $left = (int) round($days * 9 * 60 * 60);

        while ($left > 0) {
            $start = $moment->startOfDay()->setTime(8, 0);
            $end = $moment->startOfDay()->setTime(17, 0);
            if ($moment->isWeekend() || $moment->gte($end)) {
                $moment = $moment->addDay()->startOfDay()->setTime(8, 0);
                continue;
            }
            $moment = $moment->max($start);
            $available = (int) $moment->diffInSeconds($end);
            $used = min($left, $available);
            $moment = $moment->addSeconds($used);
            $left -= $used;
        }

        return $moment->toIso8601String();
    }
}
