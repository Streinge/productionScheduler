<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('orders:check-review')->dailyAt('07:00');

Schedule::command('timesheet:extend')->daily();

// Писатель очереди `onec:write-departments` из расписания убран 2026-09-27:
// в 1С пишет само сохранение плана, отказ сразу видит НПР. Команда осталась
// на случай возврата к очереди (см. CLAUDE.md, «Запись в 1С — сразу при
// сохранении»).
