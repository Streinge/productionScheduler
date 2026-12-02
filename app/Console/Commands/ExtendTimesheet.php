<?php

namespace App\Console\Commands;

use App\Support\Seamstresses\TimesheetFiller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('timesheet:extend')]
#[Description('Досчитывает табель швей на глубину из настройки PLAN_TIMESHEET_HORIZON_MONTHS')]
class ExtendTimesheet extends Command
{
    public function handle(TimesheetFiller $filler): int
    {
        $this->info('Добавлено дней табеля: '.$filler->extend());

        return self::SUCCESS;
    }
}
