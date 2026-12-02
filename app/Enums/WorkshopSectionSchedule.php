<?php

namespace App\Enums;

enum WorkshopSectionSchedule: string
{
    case Weekdays = 'weekdays';
    case TwoByTwo = 'twoByTwo';

    public function label(): string
    {
        return match($this) {
            self::Weekdays => 'Пятидневка',
            self::TwoByTwo => 'Два через два',
        };
    } 
}